<?php

namespace Tests\Feature\PublicServer;

use App\Enums\RequestState;
use App\Mail\RequestFinishedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Models\SyncUpload;
use App\Models\User;
use App\Search\CodeSearch;
use App\Support\Role;
use App\Sync\BundleExporter;
use App\Sync\StreamLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsPublishedFixture;
use Tests\TestCase;

/**
 * The sync API of the public server: the shared secret, the claim race, the state reports, and the chunked, resumable,
 * verified upload of a bundle that ends with the repository imported and its request published.
 */
class SyncApiTest extends TestCase
{
    use BuildsPublishedFixture;
    use RefreshDatabase;

    private const TOKEN = 'a-very-long-random-shared-secret-for-the-tests';

    private string $bundleDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        config(['gitchronicle.role' => Role::PUBLIC, 'gitchronicle.sync.token' => self::TOKEN, 'gitchronicle.sync.chunk_bytes' => 4096]);
        Mail::fake();
        $this->bundleDirectory = storage_path('framework/testing/sync-bundle-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->bundleDirectory);

        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function auth(?string $token = self::TOKEN): array
    {
        return $token === null ? [] : ['Authorization' => "Bearer {$token}"];
    }

    public function test_every_call_needs_the_shared_secret(): void
    {
        $this->getJson('/api/sync/requests')->assertUnauthorized();
        $this->getJson('/api/sync/requests', $this->auth('wrong-token'))->assertUnauthorized();
        $this->getJson('/api/sync/requests', $this->auth(self::TOKEN.'x'))->assertUnauthorized();
        $this->postJson('/api/sync/uploads', [], $this->auth('wrong'))->assertUnauthorized();
        $this->putJson('/api/sync/uploads/abc/chunks/0', [], $this->auth('wrong'))->assertUnauthorized();

        $this->getJson('/api/sync/requests', $this->auth())->assertOk();
    }

    public function test_an_empty_token_rejects_everything_even_an_empty_bearer(): void
    {
        config(['gitchronicle.sync.token' => '']);

        $this->getJson('/api/sync/requests')->assertUnauthorized();
        $this->getJson('/api/sync/requests', ['Authorization' => 'Bearer '])->assertUnauthorized();
        $this->getJson('/api/sync/requests', $this->auth(''))->assertUnauthorized();
        $this->getJson('/api/sync/requests', $this->auth('anything'))->assertUnauthorized();
    }

    public function test_the_api_needs_https_when_configured_and_exists_only_in_the_public_role(): void
    {
        config(['gitchronicle.sync.require_https' => true]);
        $this->getJson('/api/sync/requests', $this->auth())->assertForbidden();
        $this->getJson('https://localhost/api/sync/requests', $this->auth())->assertOk();

        config(['gitchronicle.role' => Role::FULL, 'gitchronicle.sync.require_https' => false]);
        $this->getJson('/api/sync/requests', $this->auth())->assertNotFound();
    }

    public function test_the_list_shows_the_waiting_requests_without_any_email(): void
    {
        $waiting = RepositoryRequest::factory()->create(['note' => 'please']);
        RequestSubscriber::factory()->for($waiting, 'request')->create(['email' => 'secret@example.com']);
        RepositoryRequest::factory()->inState(RequestState::Published)->create();

        $response = $this->getJson('/api/sync/requests?state=received', $this->auth())->assertOk();

        $response->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.full_name', $waiting->fullName())->assertJsonPath('requests.0.note', 'please');
        $this->assertStringNotContainsString('secret@example.com', $response->getContent());
        $this->getJson('/api/sync/requests?state=nonsense', $this->auth())->assertStatus(422);
    }

    public function test_two_claims_of_one_request_one_wins(): void
    {
        $request = RepositoryRequest::factory()->create();

        $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->assertOk()->assertJsonPath('request.state', 'claimed');
        $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->assertStatus(409);

        $this->assertSame(RequestState::Claimed, $request->fresh()->state);
    }

    public function test_the_worker_reports_processing_and_failure_with_a_reason(): void
    {
        $request = RepositoryRequest::factory()->create();
        RequestSubscriber::factory()->for($request, 'request')->create(['locale' => 'ro']);

        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'processing'], $this->auth())->assertStatus(409);
        $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth());
        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'processing'], $this->auth())->assertOk();
        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'failed'], $this->auth())->assertStatus(422);
        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'failed', 'reason' => 'The clone failed.'], $this->auth())->assertOk();

        $this->assertSame('The clone failed.', $request->fresh()->failure_reason);
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->locale === 'ro' && $mail->outcome === 'failed');
    }

    /**
     * Start an upload of the bundle in $this->bundleDirectory and return the answer.
     *
     * @return array<string, mixed>
     */
    private function startUpload(?int $requestId = null, ?string $claimToken = null): array
    {
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);

        return $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'request_id' => $requestId, 'claim_token' => $claimToken, 'manifest' => $manifest], $this->auth())->assertSuccessful()->json();
    }

    private function sendChunk(string $upload, int $number, ?string $override = null)
    {
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);
        $layout = new StreamLayout($manifest['entries'], 4096);
        $data = $override ?? $layout->readChunk($this->bundleDirectory, $number);

        return $this->call('PUT', "/api/sync/uploads/{$upload}/chunks/{$number}", [], [], [], $this->transformHeadersToServerVars($this->auth() + ['X-Chunk-Sha256' => hash('sha256', $data)]), $data);
    }

    /**
     * A fixture repository exported, its rows removed (this is "another server"), ready to be uploaded.
     */
    private function exportedBundle(): Repository
    {
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);
        $repository->delete();
        User::factory()->create(['is_admin' => true]);

        return $repository;
    }

    public function test_a_bundle_is_uploaded_in_chunks_imported_and_its_request_published(): void
    {
        $this->exportedBundle();
        $request = RepositoryRequest::factory()->create(['url' => 'https://github.com/acme/shop', 'owner' => 'acme', 'name' => 'shop']);
        RequestSubscriber::factory()->for($request, 'request')->create(['email' => 'ana@example.com']);
        $token = $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->json('claim_token');

        $upload = $this->startUpload($request->id, $token);
        $this->assertGreaterThan(1, $upload['chunk_count']);
        $this->assertSame([], $upload['received']);

        for ($number = 0; $number < $upload['chunk_count']; $number++) {
            $this->sendChunk($upload['upload'], $number)->assertOk()->assertJsonPath('already_received', false);
        }

        $response = $this->postJson("/api/sync/uploads/{$upload['upload']}/complete", [], $this->auth());
        $this->assertSame(200, $response->status(), $response->getContent());

        $repository = Repository::findOrFail($response->json('repository_id'));
        $this->assertSame('acme/shop', "{$repository->owner}/{$repository->name}");
        $this->assertSame(RequestState::Published, $request->fresh()->state);
        $this->assertSame($repository->id, $request->fresh()->repository_id);
        $this->assertCount(1, app(CodeSearch::class)->search($repository, ['checkout'], 3));
        $this->assertTrue(Storage::disk('local')->exists("media/{$repository->id}/video.mp4"));
        $this->assertFalse(Storage::disk('local')->exists('sync/uploads/'.$upload['upload']));
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->outcome === 'published');

        $this->get("/repositories/{$repository->getRouteKey()}/docs")->assertOk();
    }

    public function test_an_upload_can_be_resumed_and_a_chunk_already_received_is_not_stored_again(): void
    {
        $this->exportedBundle();
        $upload = $this->startUpload();

        $this->sendChunk($upload['upload'], 0)->assertOk();
        $this->sendChunk($upload['upload'], 1)->assertOk();

        $again = $this->startUpload();
        $this->assertSame($upload['upload'], $again['upload']);
        $this->assertSame([0, 1], $again['received']);
        $this->getJson("/api/sync/uploads/{$upload['upload']}", $this->auth())->assertJsonPath('received', [0, 1]);

        $this->sendChunk($upload['upload'], 1, 'different bytes that must be ignored')->assertOk()->assertJsonPath('already_received', true);

        $this->postJson("/api/sync/uploads/{$upload['upload']}/complete", [], $this->auth())->assertStatus(409)->assertJsonPath('missing_chunks.0', 2);
        $this->assertCount(1, SyncUpload::all());
    }

    public function test_a_chunk_of_the_wrong_length_or_hash_is_refused(): void
    {
        $this->exportedBundle();
        $upload = $this->startUpload();

        $this->sendChunk($upload['upload'], 0, 'too short')->assertStatus(422);
        $this->sendChunk($upload['upload'], 0, str_repeat('x', 4097))->assertStatus(422);

        $good = str_repeat('x', 4096);
        $this->call('PUT', "/api/sync/uploads/{$upload['upload']}/chunks/0", [], [], [], $this->transformHeadersToServerVars($this->auth() + ['X-Chunk-Sha256' => str_repeat('0', 64)]), $good)->assertStatus(422);
        $this->getJson("/api/sync/uploads/{$upload['upload']}", $this->auth())->assertJsonPath('received', []);

        $this->sendChunk($upload['upload'], 9999)->assertNotFound();
    }

    public function test_a_corrupt_file_is_found_by_its_sha256_and_only_its_chunks_are_asked_again(): void
    {
        $this->exportedBundle();
        $upload = $this->startUpload();
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);
        $layout = new StreamLayout($manifest['entries'], 4096);

        for ($number = 0; $number < $upload['chunk_count']; $number++) {
            $data = $layout->readChunk($this->bundleDirectory, $number);
            $number === 1 ? $data = str_repeat('Z', strlen($data)) : null;
            $this->call('PUT', "/api/sync/uploads/{$upload['upload']}/chunks/{$number}", [], [], [], $this->transformHeadersToServerVars($this->auth()), $data)->assertOk();
        }

        $response = $this->postJson("/api/sync/uploads/{$upload['upload']}/complete", [], $this->auth())->assertStatus(422);

        $this->assertNotEmpty($response->json('mismatched'));
        $this->assertSame(0, Repository::count());

        $again = array_diff(range(0, $upload['chunk_count'] - 1), $response->json('received'));
        $this->assertContains(1, $again);

        foreach ($again as $number) {
            $this->sendChunk($upload['upload'], $number)->assertOk();
        }

        $this->postJson("/api/sync/uploads/{$upload['upload']}/complete", [], $this->auth())->assertOk();
        $this->assertSame(1, Repository::count());
    }

    public function test_a_bundle_of_an_unknown_schema_version_is_refused_at_the_start(): void
    {
        $this->exportedBundle();
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);
        $manifest['schema_version'] = 2;

        $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'manifest' => $manifest], $this->auth())->assertStatus(422);
        $this->assertCount(0, SyncUpload::all());
    }

    public function test_unsafe_paths_and_oversized_bundles_are_refused(): void
    {
        $this->exportedBundle();
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);

        $evil = $manifest;
        $evil['entries'][0]['path'] = '../../../.env';
        $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'manifest' => $evil], $this->auth())->assertStatus(422);

        config(['gitchronicle.sync.max_bundle_bytes' => 10]);
        $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'manifest' => $manifest], $this->auth())->assertStatus(413);
    }

    public function test_a_new_bundle_of_the_same_repository_replaces_an_unfinished_upload(): void
    {
        $this->exportedBundle();
        $first = $this->startUpload();
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);
        $manifest['created_at'] = 'a newer export';

        $second = $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'manifest' => $manifest], $this->auth())->assertCreated()->json();

        $this->assertNotSame($first['upload'], $second['upload']);
        $this->assertCount(1, SyncUpload::all());
    }

    public function test_the_api_is_rate_limited_per_address(): void
    {
        config(['gitchronicle.sync.per_ip_per_minute' => 3]);

        for ($call = 0; $call < 3; $call++) {
            $this->getJson('/api/sync/requests', $this->auth())->assertOk();
        }

        $this->getJson('/api/sync/requests', $this->auth())->assertStatus(429);
    }
}
