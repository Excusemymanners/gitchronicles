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

    /** The token the fake GitHub API expects. */
    private string $expectedToken = 'test-token';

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

        $this->assertFileExists($this->root.'/.vercel/output/static/repositories/octocat/hello-world/index.html');
        Process::assertRan(fn ($process) => in_array('--prebuilt', $process->command, true) && $process->path === $this->root);

        $issue = $this->issues[1];
        $this->assertSame('published', GitHubIssues::stateOf($issue));
        $this->assertSame('closed', $issue['state']);
        $this->assertSame('/repositories/octocat/hello-world', GitHubIssues::readBody($issue['body'])['published_path']);
        $this->assertSame("Published: https://gitchronicle.vercel.app/repositories/{$repository->getRouteKey()}", end($issue['comments'])['body']);
        $this->assertSame('published', $publication->fresh()->state);

        Mail::assertQueued(IssueRequestFinishedMail::class, fn ($mail) => $mail->hasTo('someone@example.com') && $mail->locale === 'ro' && $mail->outcome === 'published'
            && $mail->link === "https://gitchronicle.vercel.app/repositories/{$repository->getRouteKey()}");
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

    public function test_an_issue_of_the_github_form_is_claimed_and_keeps_its_text_when_published(): void
    {
        Bus::fake([ProcessRepository::class]);
        $this->addFormIssue(2, 'https://github.com/octocat/Hello-World', 'professor');

        $this->artisan('public:pull')->assertSuccessful();

        $publication = SyncPublication::firstWhere('remote_request_id', 2);
        $this->assertSame('processing', $publication->state);
        $this->assertSame('https://github.com/octocat/hello-world', $publication->repository->url);
        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[2]));

        $body = $this->issues[2]['body'];
        app(IssueOutcome::class)->published(2, $publication->repository);

        $this->assertSame($body, $this->issues[2]['body']);
        $this->assertSame('closed', $this->issues[2]['state']);
        $this->assertSame("Published: https://gitchronicle.vercel.app/repositories/{$publication->repository->getRouteKey()}", end($this->issues[2]['comments'])['body']);
        // GitHub emails the visitor about the comment; this computer mails only the owner.
        Mail::assertQueued(IssueRequestFinishedMail::class, fn ($mail) => $mail->hasTo('owner@example.com'));
        Mail::assertQueuedCount(1);
    }

    public function test_a_request_for_a_published_repository_with_newer_commits_updates_it_first(): void
    {
        Bus::fake([ProcessRepository::class, PublishStaticSite::class]);
        Process::fake(['*ls-remote*' => Process::result(output: str_repeat('b', 40)."\tHEAD\n")]);
        $repository = Repository::factory()->complete()->create(['url' => 'https://github.com/octocat/hello-world', 'last_sha' => str_repeat('a', 40)]);
        $this->addFormIssue(9, 'https://github.com/octocat/Hello-World', 'professor');

        $this->artisan('public:pull')->assertSuccessful();

        $this->assertSame(RepositoryStatus::Updating, $repository->fresh()->status);
        Bus::assertDispatched(ProcessRepository::class, fn (ProcessRepository $job) => $job->repository->is($repository));
        Bus::assertNotDispatched(PublishStaticSite::class);
        $this->assertSame('processing', SyncPublication::firstWhere('remote_request_id', 9)->state);
    }

    public function test_a_request_for_an_up_to_date_published_repository_is_published_as_it_is(): void
    {
        Bus::fake([ProcessRepository::class, PublishStaticSite::class]);
        Process::fake(['*ls-remote*' => Process::result(output: str_repeat('a', 40)."\tHEAD\n")]);
        $repository = Repository::factory()->complete()->create(['url' => 'https://github.com/octocat/hello-world', 'last_sha' => str_repeat('a', 40)]);
        $this->addFormIssue(10, 'https://github.com/octocat/Hello-World', 'professor');

        $this->artisan('public:pull')->assertSuccessful();

        Bus::assertNotDispatched(ProcessRepository::class);
        Bus::assertDispatched(PublishStaticSite::class);
        $this->assertSame(RepositoryStatus::Ready, $repository->fresh()->status);
    }

    public function test_an_issue_of_the_form_without_a_github_link_fails_with_the_reason(): void
    {
        $this->addFormIssue(3, 'my project', 'professor');

        $this->artisan('public:pull')->assertSuccessful();

        $this->assertSame('failed', GitHubIssues::stateOf($this->issues[3]));
        $this->assertStringContainsString('no valid GitHub repository link', end($this->issues[3]['comments'])['body']);
    }

    public function test_form_issues_over_the_daily_limits_wait_until_the_next_day_with_one_comment(): void
    {
        Bus::fake([ProcessRepository::class]);
        config(['gitchronicle.requests.per_day' => 2, 'gitchronicle.requests.per_email_per_day' => 1]);
        $this->addFormIssue(4, 'https://github.com/octocat/one', 'professor');
        $this->addFormIssue(5, 'https://github.com/octocat/two', 'professor');
        $this->addFormIssue(6, 'https://github.com/octocat/three', 'student');
        $this->addFormIssue(7, 'https://github.com/octocat/four', 'visitor');

        $this->artisan('public:pull')->assertSuccessful();
        $this->artisan('public:pull')->assertSuccessful();

        $this->assertSame(['processing', 'received', 'processing', 'received'], array_map(fn (int $number): string => GitHubIssues::stateOf($this->issues[$number]), [4, 5, 6, 7]));
        $this->assertCount(1, $this->issues[5]['comments']);
        $this->assertStringContainsString('waits until tomorrow', $this->issues[7]['comments'][0]['body']);

        $this->travel(1)->days();
        $this->artisan('public:pull')->assertSuccessful();

        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[5]));
        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[7]));
    }

    public function test_without_a_token_the_worker_uses_the_github_cli_login(): void
    {
        Bus::fake([ProcessRepository::class]);
        Process::preventStrayProcesses();
        Process::fake(['gh auth token' => Process::result("cli-token\n")]);
        config(['gitchronicle.static_site.requests_token' => null, 'gitchronicle.static_site.requests_use_gh_cli' => true]);
        $this->expectedToken = 'cli-token';
        $this->addFormIssue(8, 'https://github.com/octocat/Hello-World', 'professor');

        $this->artisan('public:pull')->assertSuccessful();

        $this->assertSame('processing', GitHubIssues::stateOf($this->issues[8]));
        Process::assertRan('gh auth token');
    }

    public function test_a_deploy_without_the_vercel_token_uses_the_cli_login_and_the_linked_project(): void
    {
        Process::fake(['*vercel*' => Process::result("{\"url\": \"https://gitchronicle-abc.vercel.app\",\n}\n")]);
        config(['gitchronicle.static_site.token' => null, 'gitchronicle.static_site.org_id' => null, 'gitchronicle.static_site.project_id' => null]);
        $deployer = app(VercelDeployer::class);

        $this->assertFalse($deployer->isConfigured());
        File::ensureDirectoryExists($this->root.'/.vercel');
        File::put($this->root.'/.vercel/project.json', '{"projectId":"prj_1","orgId":"team_1"}');

        $this->assertSame('https://gitchronicle-abc.vercel.app', $deployer->deploy());
        Process::assertRan(fn ($process) => in_array('--prebuilt', $process->command, true) && ! in_array('--token', $process->command, true)
            && ! array_key_exists('VERCEL_ORG_ID', $process->environment));
    }

    /**
     * An issue as GitHub writes it from the issue form (.github/ISSUE_TEMPLATE/request.yml): only the "request" label.
     */
    private function addFormIssue(int $number, string $repository, string $author): void
    {
        $this->issues[$number] = [
            'number' => $number,
            'title' => "Request: {$repository}",
            'state' => 'open',
            'user' => ['login' => $author],
            'labels' => [['name' => 'request']],
            'body' => "### Repository\n\n{$repository}\n\n### Note\n\n_No response_",
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'comments' => [],
        ];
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
        $this->assertSame("Bearer {$this->expectedToken}", $request->header('Authorization')[0] ?? null);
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
