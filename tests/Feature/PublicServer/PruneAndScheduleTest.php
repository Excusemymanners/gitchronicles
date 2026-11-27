<?php

namespace Tests\Feature\PublicServer;

use App\Enums\RequestState;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Models\SyncUpload;
use App\Support\Role;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Privacy: email addresses are deleted 30 days after the request was closed. And the scheduler runs the right
 * commands in the right role.
 */
class PruneAndScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_closed_more_than_30_days_ago_is_deleted_with_its_email_addresses(): void
    {
        $old = RepositoryRequest::factory()->inState(RequestState::Published)->create(['closed_at' => now()->subDays(31)]);
        RequestSubscriber::factory()->for($old, 'request')->create(['email' => 'old@example.com']);
        $recent = RepositoryRequest::factory()->inState(RequestState::Failed)->create(['closed_at' => now()->subDays(29)]);
        RequestSubscriber::factory()->for($recent, 'request')->create(['email' => 'recent@example.com']);
        $open = RepositoryRequest::factory()->create(['created_at' => now()->subDays(90)]);
        RequestSubscriber::factory()->for($open, 'request')->create(['email' => 'open@example.com']);

        $this->artisan('public:prune')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$recent->id, $open->id], RepositoryRequest::pluck('id')->all());
        $this->assertSame(['open@example.com', 'recent@example.com'], RequestSubscriber::pluck('email')->sort()->values()->all());
    }

    public function test_the_retention_comes_from_the_configuration(): void
    {
        $request = RepositoryRequest::factory()->inState(RequestState::Rejected)->create(['closed_at' => now()->subDays(8)]);
        RequestSubscriber::factory()->for($request, 'request')->create();
        config(['gitchronicle.requests.retention_days' => 7]);

        $this->artisan('public:prune')->assertSuccessful();

        $this->assertSame(0, RepositoryRequest::count());
        $this->assertSame(0, RequestSubscriber::count());
    }

    public function test_abandoned_uploads_are_deleted_with_their_bytes(): void
    {
        $stale = SyncUpload::create(['full_name' => 'a/b', 'manifest_hash' => 'x', 'manifest' => ['entries' => []], 'total_bytes' => 0, 'chunk_count' => 0, 'received_chunks' => []]);
        Storage::disk('local')->put($stale->directory().'/stream.bin', 'bytes');
        $stale->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
        $fresh = SyncUpload::create(['full_name' => 'c/d', 'manifest_hash' => 'y', 'manifest' => ['entries' => []], 'total_bytes' => 0, 'chunk_count' => 0, 'received_chunks' => []]);

        $this->artisan('public:prune')->assertSuccessful();

        $this->assertSame([$fresh->id], SyncUpload::pluck('id')->all());
        Storage::disk('local')->assertMissing($stale->directory().'/stream.bin');
    }

    public function test_the_scheduler_pulls_only_on_the_worker_and_prunes_only_on_the_public_server(): void
    {
        $all = fn (string $role) => collect(app(Schedule::class)->events())->filter(function ($event) use ($role) {
            config(['gitchronicle.role' => $role]);

            return $event->filtersPass($this->app);
        })->map(fn ($event) => (string) $event->command)->implode(' | ');

        $worker = $all(Role::WORKER);
        $public = $all(Role::PUBLIC);
        $full = $all(Role::FULL);

        $this->assertStringContainsString('public:pull', $worker);
        $this->assertStringNotContainsString('public:pull', $public);
        $this->assertStringNotContainsString('public:pull', $full);
        $this->assertStringContainsString('public:prune', $public);
        $this->assertStringNotContainsString('public:prune', $worker);
        $this->assertStringNotContainsString('repositories:check-updates', $public);
        $this->assertStringNotContainsString('repositories:consult', $public);
        // The scheduled update check is off unless UPDATES_CHECK_CRON is set (config/gitchronicle.php).
        $this->assertStringNotContainsString('repositories:check-updates', $worker);
    }
}
