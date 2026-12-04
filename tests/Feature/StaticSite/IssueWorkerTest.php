<?php

namespace Tests\Feature\StaticSite;

use App\Enums\RepositoryStatus;
use App\Jobs\ProcessRepository;
use App\Jobs\PublishStaticSite;
use App\Mail\IssueRequestFinishedMail;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Models\User;
use App\StaticSite\SiteExporter;
use App\StaticSite\StaticExport;
use App\StaticSite\VercelDeployer;
use App\Support\StoredMessage;
use App\Sync\GitHubIssues;
use App\Sync\IssueOutcome;
use App\Sync\PublicationCoordinator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The owner's computer with PUBLIC_TARGET=vercel, against a fake GitHub API (the requests repository in memory):
 * claiming a request, the lease (heartbeat, taking back a forgotten claim), publishing (export, deploy, issue, mails)
 * and failing.
 */
class IssueWorkerTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.github.test/repos/owner/requests';

    /**
     * The issues of the fake requests repository, by number, each with its comments.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $issues = [];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/static-worker-'.uniqid());
        config([
            'gitchronicle.role' => 'worker',
            'gitchronicle.public_target' => 'vercel',
            'gitchronicle.requests.owner_address' => 'owner@example.com',
            'gitchronicle.static_site' => [
                ...config('gitchronicle.static_site'),
                'path' => $this->root,
                'site_url' => 'https://gitchronicle.vercel.app',
                'requests_repo' => 'owner/requests',
                'requests_token' => 'test-token',
                'github_api' => 'https://api.github.test',
                'token' => 'vercel-token',
                'org_id' => 'team_1',
                'project_id' => 'prj_1',
                'lease_hours' => 6,
            ],
        ]);

        Mail::fake();
        Storage::fake('local');
        Http::fake(fn (Request $request) => $this->github($request));
        User::factory()->create(['is_admin' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        StaticExport::end();

        parent::tearDown();
    }

    public function test_a_received_request_is_claimed_with_a_lease_and_starts_the_pipeline(): void
    {
        Bus::fake([ProcessRepository::class]);
        $this->addIssue(1, 'received', 'https://github.com/octocat/Hello-World');

        $this->artisan('public:pull')->assertSuccessful();

        $publication = SyncPublication::firstWhere('remote_request_id', 1);

        $this->assertSame('processing', $publication->state);
        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[1]));
        $this->assertStringContainsString("<!-- gitchronicle:lease {$publication->claim_token} -->", $this->issues[1]['comments'][0]['body']);
        $this->assertSame('https://github.com/octocat/hello-world', $publication->repository->url);
        Bus::assertDispatched(ProcessRepository::class);
    }

    public function test_a_forgotten_claim_is_taken_back_and_claimed_again_but_a_recent_one_waits(): void
    {
        Bus::fake([ProcessRepository::class]);
        $this->addIssue(1, 'claimed', 'https://github.com/octocat/Hello-World', [$this->leaseComment('a', now()->subHours(7))]);
        $this->addIssue(2, 'processing', 'https://github.com/octocat/Spoon-Knife', [$this->leaseComment('b', now()->subHour())]);

        $this->artisan('public:pull')->assertSuccessful();

        $bodies = array_column($this->issues[1]['comments'], 'body');
        $this->assertStringContainsString('gitchronicle:released '.str_repeat('a', 32), $bodies[1]);
        $this->assertStringContainsString('gitchronicle:lease', $bodies[2]);
        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[1]));

        $this->assertCount(1, $this->issues[2]['comments']);
        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[2]));
        $this->assertNull(SyncPublication::firstWhere('remote_request_id', 2));
    }

    public function test_a_claim_this_computer_holds_gets_a_heartbeat_once_an_hour(): void
    {
        $repository = Repository::factory()->create(['status' => RepositoryStatus::Analyzing]);
        $token = str_repeat('c', 32);
        SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $repository->id, 'state' => 'processing', 'claim_token' => $token]);
        $this->addIssue(1, 'processing', $repository->url, [$this->leaseComment('c', now()->subHours(2))]);

        $this->artisan('public:pull')->assertSuccessful();
        $this->artisan('public:pull')->assertSuccessful();

        $this->assertCount(2, $this->issues[1]['comments']);
        $this->assertStringContainsString("<!-- gitchronicle:heartbeat {$token} -->", $this->issues[1]['comments'][1]['body']);
        $this->assertSame('processing', SyncPublication::firstWhere('remote_request_id', 1)->state);
    }

    public function test_a_finished_repository_is_exported_deployed_and_its_request_closed_with_mails(): void
    {
        Process::fake(['*vercel*' => Process::result("Inspect: https://vercel.com/x\nProduction: https://gitchronicle-abc.vercel.app\n")]);
        $this->withoutVite();
        $repository = Repository::factory()->complete()->create(['owner' => 'octocat', 'name' => 'hello-world', 'url' => 'https://github.com/octocat/hello-world']);
        $publication = SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $repository->id, 'state' => 'pushing', 'claim_token' => str_repeat('d', 32)]);
        $this->addIssue(1, 'processing', $repository->url, [$this->leaseComment('d', now())]);

        (new PublishStaticSite($publication->id))->handle(app(SiteExporter::class), app(VercelDeployer::class), app(IssueOutcome::class));

        $this->assertFileExists($this->root."/.vercel/output/static/repositories/{$repository->id}/index.html");
        Process::assertRan(fn ($process) => in_array('--prebuilt', $process->command, true) && $process->path === $this->root);

        $issue = $this->issues[1];
        $this->assertSame('published', GitHubIssues::stateOf($issue));
        $this->assertSame('closed', $issue['state']);
        $this->assertSame("/repositories/{$repository->id}", GitHubIssues::readBody($issue['body'])['published_path']);
        $this->assertSame("Published: https://gitchronicle.vercel.app/repositories/{$repository->id}", end($issue['comments'])['body']);
        $this->assertSame('published', $publication->fresh()->state);

        Mail::assertQueued(IssueRequestFinishedMail::class, fn ($mail) => $mail->hasTo('someone@example.com') && $mail->locale === 'ro' && $mail->outcome === 'published'
            && $mail->link === "https://gitchronicle.vercel.app/repositories/{$repository->id}");
        Mail::assertQueued(IssueRequestFinishedMail::class, fn ($mail) => $mail->hasTo('owner@example.com') && $mail->forOwner);
        Mail::assertQueuedCount(2);
    }

    public function test_a_failed_repository_fails_its_request_with_the_reason_and_mails(): void
    {
        $repository = Repository::factory()->create(['status' => RepositoryStatus::Failed, 'error' => StoredMessage::make('repositories.errors.clone_failed')]);
        SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $repository->id, 'state' => 'processing', 'claim_token' => str_repeat('e', 32)]);
        $this->addIssue(1, 'processing', $repository->url, [$this->leaseComment('e', now())]);

        app(PublicationCoordinator::class)->check($repository);

        $this->assertSame('failed', GitHubIssues::stateOf($this->issues[1]));
        $this->assertSame('closed', $this->issues[1]['state']);
        $this->assertStringStartsWith('Failed: ', end($this->issues[1]['comments'])['body']);
        Mail::assertQueued(IssueRequestFinishedMail::class, fn ($mail) => $mail->hasTo('someone@example.com') && $mail->outcome === 'failed' && filled($mail->reason));
    }

    public function test_a_finished_repository_queues_the_static_publication_and_a_failed_one_is_retried_by_the_next_pull(): void
    {
        Bus::fake([PublishStaticSite::class]);
        $repository = Repository::factory()->complete()->create();
        $publication = SyncPublication::create(['remote_request_id' => 1, 'repository_id' => $repository->id, 'state' => 'processing', 'claim_token' => str_repeat('f', 32)]);
        Cache::put("publication:pictures:{$repository->id}:{$repository->last_sha}", true);

        app(PublicationCoordinator::class)->check($repository);
        Bus::assertDispatched(PublishStaticSite::class, fn ($job) => $job->publicationId === $publication->id);

        (new PublishStaticSite($publication->id))->failed(new \RuntimeException('vercel deploy failed'));
        $this->assertSame('push_failed', $publication->fresh()->state);

        $this->addIssue(1, 'processing', $repository->url, [$this->leaseComment('f', now())]);
        $this->artisan('public:pull')->assertSuccessful();

        Bus::assertDispatchedTimes(PublishStaticSite::class, 2);
    }

    public function test_pull_without_the_requests_settings_only_warns(): void
    {
        config(['gitchronicle.static_site.requests_token' => null]);

        $this->artisan('public:pull')->expectsOutputToContain('GITHUB_REQUESTS_TOKEN')->assertSuccessful();
    }

    /**
     * @param  list<array<string, mixed>>  $comments
     */
    private function addIssue(int $number, string $state, string $url, array $comments = []): void
    {
        $this->issues[$number] = [
            'number' => $number,
            'title' => trim((string) parse_url($url, PHP_URL_PATH), '/'),
            'state' => 'open',
            'labels' => [['name' => 'request'], ['name' => $state]],
            'body' => GitHubIssues::writeBody(['url' => $url, 'full_name' => trim((string) parse_url($url, PHP_URL_PATH), '/'), 'token' => str_repeat('9', 32), 'requesters' => [
                ['email' => 'someone@example.com', 'language' => 'ro', 'note' => null, 'ip_hash' => 'x', 'created_at' => now()->toIso8601String()],
            ]]),
            'created_at' => now()->subDay()->toIso8601String(),
            'updated_at' => now()->subDay()->toIso8601String(),
            'comments' => $comments,
        ];
    }

    /**
     * @return array{body: string, created_at: string}
     */
    private function leaseComment(string $letter, \DateTimeInterface $at): array
    {
        return ['body' => '<!-- gitchronicle:lease '.str_repeat($letter, 32)." -->\nClaimed.", 'created_at' => $at->format(DATE_ATOM)];
    }

    /**
     * The fake GitHub API of the requests repository.
     */
    private function github(Request $request): mixed
    {
        $this->assertSame('Bearer test-token', $request->header('Authorization')[0] ?? null);
        $path = substr(strtok($request->url(), '?'), strlen(self::API));
        $data = $request->data();

        if ($path === '/labels') {
            return Http::response($request->method() === 'GET' ? [['name' => 'request']] : [], $request->method() === 'GET' ? 200 : 201);
        }

        if ($path === '/issues' && $request->method() === 'GET') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $labels = explode(',', (string) ($query['labels'] ?? ''));

            return Http::response(array_values(array_filter($this->issues, fn (array $issue): bool => $issue['state'] === 'open'
                && array_diff($labels, array_column($issue['labels'], 'name')) === [])));
        }

        if (preg_match('#^/issues/(\d+)(/labels|/comments)?$#', $path, $match) === 1 && isset($this->issues[(int) $match[1]])) {
            $issue = &$this->issues[(int) $match[1]];

            match (true) {
                ($match[2] ?? '') === '/labels' => $issue['labels'] = array_map(fn (string $name): array => ['name' => $name], $data['labels']),
                ($match[2] ?? '') === '/comments' && $request->method() === 'POST' => $issue['comments'][] = ['body' => $data['body'], 'created_at' => now()->toIso8601String()],
                $request->method() === 'PATCH' => $issue = [...$issue, ...$data],
                default => null,
            };

            return Http::response(($match[2] ?? '') === '/comments' && $request->method() === 'GET' ? $issue['comments'] : $issue);
        }

        return Http::response(['message' => 'Not Found'], 404);
    }
}
