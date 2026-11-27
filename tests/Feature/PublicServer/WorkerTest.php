<?php

namespace Tests\Feature\PublicServer;

use App\Enums\ConsultingStatus;
use App\Enums\MediaStatus;
use App\Enums\ProcessingTrigger;
use App\Enums\RepositoryStatus;
use App\Jobs\FinishProcessing;
use App\Jobs\ProcessRepository;
use App\Jobs\PushRepositoryBundle;
use App\Models\ConsultingReport;
use App\Models\MediaAsset;
use App\Models\ProcessingRun;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Models\User;
use App\Support\Role;
use App\Support\StoredMessage;
use App\Sync\PublicationCoordinator;
use App\Sync\PullRequests;
use App\Sync\SyncClient;
use App\Sync\SyncFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\BuildsPublishedFixture;
use Tests\TestCase;

/**
 * The owner's computer: it pulls requests (one claim each), processes them with the normal pipeline, uploads a
 * repository only when everything is finished, reports failures, and uploads by hand with public:push.
 * The public server is always faked.
 */
class WorkerTest extends TestCase
{
    use BuildsPublishedFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gitchronicle.role' => Role::WORKER,
            'gitchronicle.sync.server_url' => 'https://public.example.test',
            'gitchronicle.sync.token' => 'worker-secret-token-value',
            'gitchronicle.sync.chunk_bytes' => 4096,
        ]);
        Sleep::fake();
    }

    /**
     * @return list<HttpRequest>
     */
    private function sent(string $needle): array
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), $needle))->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_the_client_sends_the_token_and_never_shows_it_in_an_error(): void
    {
        Http::fake(['public.example.test/*' => Http::response(['message' => 'Unauthorized.'], 401)]);

        try {
            app(SyncClient::class)->requests();
            $this->fail('A 401 must raise.');
        } catch (SyncFailed $exception) {
            $this->assertStringContainsString('401', $exception->getMessage());
            $this->assertStringNotContainsString('worker-secret-token-value', $exception->getMessage());
        }

        $this->assertSame('Bearer worker-secret-token-value', $this->sent('api/sync/requests')[0]->header('Authorization')[0]);
    }

    public function test_the_client_refuses_to_work_without_configuration(): void
    {
        config(['gitchronicle.sync.token' => '']);

        $this->expectException(SyncFailed::class);

        app(SyncClient::class)->requests();
    }

    public function test_pull_claims_each_request_adds_the_repository_for_the_admin_and_reports_processing(): void
    {
        Bus::fake([ProcessRepository::class]);
        $admin = User::factory()->create(['is_admin' => true]);
        Http::fake([
            'public.example.test/api/sync/requests?state=received' => Http::response(['requests' => [
                ['id' => 7, 'url' => 'https://github.com/octocat/hello', 'full_name' => 'octocat/hello'],
                ['id' => 8, 'url' => 'https://github.com/octocat/taken', 'full_name' => 'octocat/taken'],
            ]]),
            'public.example.test/api/sync/requests/7/claim' => Http::response(['request' => ['id' => 7], 'claim_token' => 'tok-7']),
            'public.example.test/api/sync/requests/8/claim' => Http::response(['message' => 'taken'], 409),
            'public.example.test/api/sync/requests/7/state' => Http::response(['request' => ['id' => 7]]),
            'public.example.test/api/sync/requests?state=*' => Http::response(['requests' => []]),
        ]);

        $result = app(PullRequests::class)->run();

        $this->assertSame(['claimed' => 1, 'retried' => 0], $result);
        $repository = Repository::sole();
        $this->assertSame('https://github.com/octocat/hello', $repository->url);
        $this->assertSame($admin->id, $repository->user_id);
        Bus::assertDispatched(ProcessRepository::class);
        $this->assertSame('processing', SyncPublication::sole()->state);
        $this->assertCount(1, $this->sent('requests/7/state'));
        $this->assertSame('processing', $this->sent('requests/7/state')[0]['state']);
        $this->assertCount(0, $this->sent('requests/8/state'));
    }

    public function test_a_problem_after_the_claim_is_reported_as_a_failure_of_that_request(): void
    {
        Http::fake([
            'public.example.test/api/sync/requests?state=received' => Http::response(['requests' => [['id' => 7, 'url' => 'https://github.com/octocat/hello']]]),
            'public.example.test/api/sync/requests/7/claim' => Http::response(['claim_token' => 'tok']),
            'public.example.test/api/sync/requests/7/state' => Http::response([]),
            'public.example.test/api/sync/requests?state=*' => Http::response(['requests' => []]),
        ]);

        app(PullRequests::class)->run();

        $this->assertSame('failed', $this->sent('requests/7/state')[0]['state']);
        $this->assertSame('failed', SyncPublication::sole()->state);
    }

    public function test_a_repository_is_uploaded_only_when_media_and_report_are_finished_and_only_once(): void
    {
        Bus::fake([PushRepositoryBundle::class]);
        $repository = Repository::factory()->ready()->create();
        $publication = SyncPublication::create(['remote_request_id' => 3, 'repository_id' => $repository->id, 'state' => 'processing']);
        $coordinator = app(PublicationCoordinator::class);

        $coordinator->check($repository);
        Bus::assertNotDispatched(PushRepositoryBundle::class);

        Cache::put("publication:pictures:{$repository->id}:{$repository->last_sha}", true);
        $video = MediaAsset::factory()->for($repository)->create(['status' => MediaStatus::Running]);
        $coordinator->check($repository);
        Bus::assertNotDispatched(PushRepositoryBundle::class);

        $video->update(['status' => MediaStatus::Ready]);
        $report = ConsultingReport::factory()->for($repository)->create(['status' => ConsultingStatus::Running]);
        $coordinator->check($repository);
        Bus::assertNotDispatched(PushRepositoryBundle::class);

        $report->update(['status' => ConsultingStatus::Ready]);
        $coordinator->check($repository);
        $coordinator->check($repository);

        Bus::assertDispatchedTimes(PushRepositoryBundle::class, 1);
        $this->assertSame('pushing', $publication->fresh()->state);
    }

    public function test_the_end_of_the_pipeline_jobs_is_the_trigger_no_polling(): void
    {
        Bus::fake([PushRepositoryBundle::class]);
        $repository = Repository::factory()->ready()->create(['status' => RepositoryStatus::Updating]);
        SyncPublication::create(['remote_request_id' => 3, 'repository_id' => $repository->id, 'state' => 'processing']);
        $run = ProcessingRun::factory()->for($repository)->create(['trigger' => ProcessingTrigger::Add]);

        // FinishProcessing makes the repository ready and queues the README pictures (sync queue: they run right away).
        FinishProcessing::dispatchSync($repository, $run);

        Bus::assertDispatchedTimes(PushRepositoryBundle::class, 1);
    }

    public function test_a_failed_repository_is_reported_to_the_public_server_with_its_message(): void
    {
        Http::fake(['public.example.test/*' => Http::response([])]);
        $repository = Repository::factory()->ready()->create();
        SyncPublication::create(['remote_request_id' => 3, 'repository_id' => $repository->id, 'state' => 'processing']);

        $repository->update(['status' => RepositoryStatus::Failed, 'error' => StoredMessage::make('repositories.errors.clone_failed')]);

        $report = $this->sent('requests/3/state');
        $this->assertCount(1, $report);
        $this->assertSame('failed', $report[0]['state']);
        $this->assertNotEmpty($report[0]['reason']);
        $this->assertSame('failed', SyncPublication::sole()->state);
    }

    public function test_nothing_happens_for_repositories_nobody_requested_or_outside_the_worker_role(): void
    {
        Bus::fake([PushRepositoryBundle::class]);
        Http::fake();
        $repository = Repository::factory()->ready()->create();
        Cache::put("publication:pictures:{$repository->id}:{$repository->last_sha}", true);

        app(PublicationCoordinator::class)->check($repository);

        SyncPublication::create(['remote_request_id' => 3, 'repository_id' => $repository->id, 'state' => 'processing']);
        config(['gitchronicle.role' => Role::FULL]);
        app(PublicationCoordinator::class)->check($repository);

        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_push_uploads_only_the_chunks_the_server_does_not_have(): void
    {
        $repository = $this->publishedFixture();
        $chunkCount = null;

        Http::fake(function (HttpRequest $request) use (&$chunkCount) {
            $url = $request->url();

            if (str_ends_with($url, '/api/sync/uploads')) {
                $manifest = $request['manifest'];
                $total = array_sum(array_column($manifest['entries'], 'size'));
                $chunkCount = (int) ceil($total / 4096);

                return Http::response(['upload' => 'u-1', 'chunk_bytes' => 4096, 'chunk_count' => $chunkCount, 'received' => [0, 1], 'state' => 'open'], 201);
            }

            if (str_contains($url, '/chunks/')) {
                return Http::response(['already_received' => false]);
            }

            return Http::response(['repository_id' => 5, 'url' => 'https://public.example.test/repositories/5']);
        });

        $this->artisan('public:push', ['repository' => (string) $repository->id])->assertSuccessful();

        $chunks = $this->sent('/chunks/');
        $this->assertCount($chunkCount - 2, $chunks);
        $this->assertSame('application/octet-stream', $chunks[0]->header('Content-Type')[0]);
        $this->assertNotEmpty($chunks[0]->header('X-Chunk-Sha256')[0]);
        $this->assertCount(1, $this->sent('/complete'));
        $this->assertDirectoryDoesNotExist(\Storage::disk('local')->path("sync/bundles/{$repository->id}"));
    }

    public function test_push_by_hand_needs_a_ready_repository_and_the_worker_role(): void
    {
        $pending = Repository::factory()->create();

        $this->artisan('public:push', ['repository' => (string) $pending->id])->assertFailed();

        config(['gitchronicle.role' => Role::FULL]);
        $this->artisan('public:push', ['--all' => true])->assertFailed();
        $this->artisan('public:pull')->assertSuccessful();
    }

    public function test_status_lists_what_the_server_has_and_what_waits(): void
    {
        Http::fake([
            'public.example.test/api/sync/repositories' => Http::response(['repositories' => [['id' => 1, 'full_name' => 'acme/shop', 'last_sha' => str_repeat('c', 40), 'updated_at' => null]]]),
            'public.example.test/api/sync/requests*' => Http::response(['requests' => [['id' => 4, 'full_name' => 'octocat/hello', 'created_at' => '2026-11-27T10:00:00Z']]]),
        ]);

        $this->artisan('public:status')->expectsOutputToContain('acme/shop')->expectsOutputToContain('octocat/hello')->assertSuccessful();
    }

    public function test_failed_uploads_are_queued_again_by_the_next_pull(): void
    {
        Bus::fake([PushRepositoryBundle::class]);
        $repository = Repository::factory()->ready()->create();
        $publication = SyncPublication::create(['remote_request_id' => 3, 'repository_id' => $repository->id, 'state' => 'push_failed', 'claim_token' => 'tok-3']);
        Http::fake([
            'public.example.test/api/sync/requests?state=claimed' => Http::response(['requests' => [['id' => 3, 'claim_token' => 'tok-3']]]),
            'public.example.test/api/sync/requests/3/heartbeat' => Http::response(['ok' => true]),
            'public.example.test/*' => Http::response(['requests' => []]),
        ]);

        $this->assertSame(['claimed' => 0, 'retried' => 1], app(PullRequests::class)->run());

        Bus::assertDispatched(PushRepositoryBundle::class, fn ($job) => $job->publicationId === $publication->id);
    }
}
