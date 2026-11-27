<?php

namespace Tests\Feature\PublicServer;

use App\Enums\RepositoryStatus;
use App\Enums\RequestState;
use App\Jobs\PushRepositoryBundle;
use App\Mail\RequestFinishedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Models\SyncPublication;
use App\Requests\RequestTransitions;
use App\Support\Role;
use App\Sync\BundleExporter;
use App\Sync\PullRequests;
use App\Sync\StreamLayout;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\Concerns\BuildsPublishedFixture;
use Tests\TestCase;

/**
 * A claim is a lease: heartbeats renew it, a silent worker loses it (three times: the request fails), the worker
 * resumes or releases what it holds when it starts, and a worker whose lease was taken over cannot publish.
 */
class ClaimLeaseTest extends TestCase
{
    use BuildsPublishedFixture;
    use RefreshDatabase;

    private const TOKEN = 'lease-test-shared-secret-token-value-1234';

    protected function setUp(): void
    {
        parent::setUp();

        config(['gitchronicle.role' => Role::PUBLIC, 'gitchronicle.sync.token' => self::TOKEN, 'gitchronicle.sync.chunk_bytes' => 4096]);
        Mail::fake();
        Sleep::fake();
    }

    /**
     * @return array<string, string>
     */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN];
    }

    private function claimed(): array
    {
        $request = RepositoryRequest::factory()->create(['url' => 'https://github.com/acme/shop', 'owner' => 'acme', 'name' => 'shop']);
        RequestSubscriber::factory()->for($request, 'request')->create();
        $token = $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->assertOk()->json('claim_token');

        return [$request, $token];
    }

    public function test_a_claim_returns_a_token_and_a_heartbeat_renews_the_lease(): void
    {
        [$request, $token] = $this->claimed();

        $this->assertSame(40, strlen($token));
        $this->assertNotNull($request->fresh()->heartbeat_at);

        $this->travel(3)->hours();
        $this->postJson("/api/sync/requests/{$request->id}/heartbeat", ['claim_token' => $token], $this->auth())->assertOk();
        $this->assertTrue($request->fresh()->heartbeat_at->isAfter(now()->subMinute()));

        $this->postJson("/api/sync/requests/{$request->id}/heartbeat", ['claim_token' => 'not-the-token'], $this->auth())->assertStatus(409);
        $this->postJson("/api/sync/requests/{$request->id}/heartbeat", [], $this->auth())->assertStatus(422);
    }

    public function test_a_request_whose_heartbeat_is_too_old_goes_back_to_received_without_any_mail(): void
    {
        [$request] = $this->claimed();

        $this->travel(5)->hours();
        $this->artisan('public:release-stale')->assertSuccessful();
        $this->assertSame(RequestState::Claimed, $request->fresh()->state);

        $this->travel(2)->hours();
        $this->artisan('public:release-stale')->assertSuccessful();

        $fresh = $request->fresh();
        $this->assertSame(RequestState::Received, $fresh->state);
        $this->assertNull($fresh->claim_token);
        $this->assertSame(1, $fresh->release_count);
        Mail::assertNothingQueued();
    }

    public function test_the_timeout_comes_from_the_configuration_and_a_heartbeat_keeps_the_request(): void
    {
        config(['gitchronicle.requests.claim_timeout_hours' => 1]);
        [$request, $token] = $this->claimed();

        $this->travel(50)->minutes();
        $this->postJson("/api/sync/requests/{$request->id}/heartbeat", ['claim_token' => $token], $this->auth())->assertOk();
        $this->travel(50)->minutes();
        $this->artisan('public:release-stale')->assertSuccessful();

        $this->assertSame(RequestState::Claimed, $request->fresh()->state);
    }

    public function test_the_third_release_fails_the_request_and_sends_the_failed_mails(): void
    {
        $transitions = app(RequestTransitions::class);
        $request = RepositoryRequest::factory()->create();
        RequestSubscriber::factory()->for($request, 'request')->create(['email' => 'ana@example.com']);

        foreach ([1, 2, 3] as $round) {
            $transitions->claim($request);
            $this->travel(7)->hours();
            $this->artisan('public:release-stale')->assertSuccessful();
        }

        $fresh = $request->fresh();
        $this->assertSame(RequestState::Failed, $fresh->state);
        $this->assertSame('The processing computer stopped three times while working on it.', $fresh->failure_reason);
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->outcome === 'failed');
        Mail::assertQueued(RequestFinishedMail::class, 1);
    }

    public function test_the_worker_can_release_a_claim_itself_and_a_retry_resets_the_count(): void
    {
        [$request, $token] = $this->claimed();

        $this->postJson("/api/sync/requests/{$request->id}/release", ['claim_token' => 'wrong'], $this->auth())->assertStatus(409);
        $this->postJson("/api/sync/requests/{$request->id}/release", ['claim_token' => $token], $this->auth())->assertOk();
        $this->assertSame(RequestState::Received, $request->fresh()->state);

        $transitions = app(RequestTransitions::class);
        $transitions->claim($request);
        $transitions->fail($request->fresh(), 'boom');
        $transitions->retry($request->fresh());
        $this->assertSame(0, $request->fresh()->release_count);
    }

    public function test_a_worker_with_a_stale_claim_cannot_report_or_publish_over_a_newer_claim(): void
    {
        [$request, $oldToken] = $this->claimed();
        app(RequestTransitions::class)->release($request->fresh(), $oldToken);
        $newToken = $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->assertOk()->json('claim_token');
        $this->assertNotSame($oldToken, $newToken);

        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'failed', 'reason' => 'x', 'claim_token' => $oldToken], $this->auth())->assertStatus(409);
        $this->postJson("/api/sync/requests/{$request->id}/state", ['state' => 'processing', 'claim_token' => $newToken], $this->auth())->assertOk();

        $directory = storage_path('framework/testing/lease-bundle-'.bin2hex(random_bytes(4)));
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $directory);
        $repository->delete();
        $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true);

        foreach ([null, $oldToken] as $bad) {
            $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'request_id' => $request->id, 'claim_token' => $bad, 'manifest' => $manifest], $this->auth())->assertStatus(409);
        }

        $this->assertSame(0, Repository::count());
        File::deleteDirectory($directory);
    }

    public function test_a_lease_taken_over_during_the_upload_stops_the_import(): void
    {
        [$request, $token] = $this->claimed();
        $directory = storage_path('framework/testing/lease-bundle-'.bin2hex(random_bytes(4)));
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $directory);
        $repository->delete();
        $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true);
        $layout = new StreamLayout($manifest['entries'], 4096);

        $upload = $this->postJson('/api/sync/uploads', ['full_name' => 'acme/shop', 'request_id' => $request->id, 'claim_token' => $token, 'manifest' => $manifest], $this->auth())->assertCreated()->json();

        for ($number = 0; $number < $upload['chunk_count']; $number++) {
            $this->call('PUT', "/api/sync/uploads/{$upload['upload']}/chunks/{$number}", [], [], [], $this->transformHeadersToServerVars($this->auth()), $layout->readChunk($directory, $number))->assertOk();
        }

        $this->travel(7)->hours();
        $this->artisan('public:release-stale')->assertSuccessful();
        $this->postJson("/api/sync/requests/{$request->id}/claim", [], $this->auth())->assertOk();

        $this->postJson("/api/sync/uploads/{$upload['upload']}/complete", [], $this->auth())->assertStatus(409);

        $this->assertSame(0, Repository::count());
        $this->assertSame(RequestState::Claimed, $request->fresh()->state);
        File::deleteDirectory($directory);
    }

    /**
     * @return list<HttpRequest>
     */
    private function sent(string $needle): array
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), $needle))->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_when_the_worker_starts_it_resumes_what_it_holds_and_releases_the_rest(): void
    {
        config(['gitchronicle.role' => Role::WORKER, 'gitchronicle.sync.server_url' => 'https://public.example.test']);
        Bus::fake([PushRepositoryBundle::class]);

        $finished = Repository::factory()->ready()->create();
        Cache::put("publication:pictures:{$finished->id}:{$finished->last_sha}", true);
        SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $finished->id, 'state' => 'processing', 'claim_token' => 'tok-1']);
        SyncPublication::create(['remote_request_id' => 2, 'repository_id' => Repository::factory()->create()->id, 'state' => 'processing', 'claim_token' => 'old-2']);
        $gone = SyncPublication::create(['remote_request_id' => 4, 'repository_id' => null, 'state' => 'processing', 'claim_token' => 'tok-4']);

        Http::fake([
            'public.example.test/api/sync/requests?state=claimed' => Http::response(['requests' => [
                ['id' => 1, 'claim_token' => 'tok-1'],
                ['id' => 2, 'claim_token' => 'newer-2'],
                ['id' => 3, 'claim_token' => 'tok-3'],
            ]]),
            'public.example.test/api/sync/requests?state=processing' => Http::response(['requests' => []]),
            'public.example.test/*' => Http::response(['ok' => true]),
        ]);

        app(PullRequests::class)->run();

        $this->assertCount(1, $this->sent('requests/1/heartbeat'));
        $this->assertSame('tok-1', $this->sent('requests/1/heartbeat')[0]['claim_token']);
        Bus::assertDispatchedTimes(PushRepositoryBundle::class, 1);
        $this->assertCount(1, $this->sent('requests/2/release'));
        $this->assertCount(1, $this->sent('requests/3/release'));
        $this->assertCount(0, $this->sent('requests/2/heartbeat'));
        $this->assertSame('abandoned', $gone->fresh()->state);
    }

    public function test_a_worker_whose_heartbeat_is_refused_abandons_the_publication(): void
    {
        config(['gitchronicle.role' => Role::WORKER, 'gitchronicle.sync.server_url' => 'https://public.example.test']);
        Bus::fake([PushRepositoryBundle::class]);
        $repository = Repository::factory()->create(['status' => RepositoryStatus::Updating]);
        $publication = SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $repository->id, 'state' => 'processing', 'claim_token' => 'tok-1']);
        Http::fake([
            'public.example.test/api/sync/requests?state=claimed' => Http::response(['requests' => [['id' => 1, 'claim_token' => 'tok-1']]]),
            'public.example.test/api/sync/requests?state=processing' => Http::response(['requests' => []]),
            'public.example.test/api/sync/requests/1/heartbeat' => Http::response(['message' => 'no'], 409),
            'public.example.test/*' => Http::response([]),
        ]);

        app(PullRequests::class)->run();

        $this->assertSame('abandoned', $publication->fresh()->state);
        Bus::assertNothingDispatched();
    }

    public function test_the_stale_release_runs_every_ten_minutes_only_on_the_public_server(): void
    {
        $commands = fn (string $role) => collect(app(Schedule::class)->events())->filter(function ($event) use ($role) {
            config(['gitchronicle.role' => $role]);

            return $event->filtersPass($this->app);
        })->map(fn ($event) => (string) $event->command)->implode('|');

        $this->assertStringContainsString('public:release-stale', $commands(Role::PUBLIC));
        $this->assertStringNotContainsString('public:release-stale', $commands(Role::WORKER));
    }
}
