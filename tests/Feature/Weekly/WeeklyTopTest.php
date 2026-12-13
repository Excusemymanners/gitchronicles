<?php

namespace Tests\Feature\Weekly;

use App\Jobs\ProcessRepository;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\User;
use App\Models\WatchedRepository;
use App\Models\WeeklyPick;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * „Top săptămânal”: weekly:pick takes the ten repositories of the 7-day ranking, sends them to be documented and /weekly shows them.
 */
class WeeklyTopTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> what the faked GitHub answers for a repository, by lower-case full name */
    private array $github = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 04:00:00'); // a Monday
        Cache::flush();
        Http::fake(['api.github.com/repos/*' => function ($request) {
            $fullName = strtolower(implode('/', array_slice(explode('/', parse_url($request->url(), PHP_URL_PATH)), 2, 2)));

            return Http::response(array_replace([
                'full_name' => $fullName, 'private' => false, 'fork' => false, 'size' => 2048,
                'owner' => ['avatar_url' => 'https://example.test/a.png'], 'stargazers_count' => 1, 'forks_count' => 0, 'default_branch' => 'main',
            ], $this->github[$fullName] ?? []));
        }]);
    }

    public function test_the_public_server_requests_the_ten_repositories_that_gained_the_most_stars(): void
    {
        config(['gitchronicle.role' => Role::PUBLIC, 'gitchronicle.requests.max_repo_mb' => 300]);

        foreach (range(1, 13) as $i) {
            $this->watch("owner-{$i}/repo", 1000, 1000 + $i * 10);
        }

        $this->github['owner-13/repo'] = ['fork' => true];
        $this->github['owner-12/repo'] = ['size' => 400 * 1024];

        $this->artisan('weekly:pick')->assertSuccessful();

        $picks = WeeklyPick::orderBy('position')->get();
        $this->assertSame(
            ['owner-11/repo', 'owner-10/repo', 'owner-9/repo', 'owner-8/repo', 'owner-7/repo', 'owner-6/repo', 'owner-5/repo', 'owner-4/repo', 'owner-3/repo', 'owner-2/repo'],
            $picks->pluck('full_name')->all(),
        );
        $this->assertSame('2026-12-14', $picks->first()->week_start->toDateString());
        $this->assertSame(110, $picks->first()->growth);
        $this->assertSame(10, RepositoryRequest::count());
        $this->assertSame('https://github.com/owner-11/repo', $picks->first()->repositoryRequest->url);
    }

    public function test_link_lists_are_skipped_and_an_owner_gets_one_place(): void
    {
        config(['gitchronicle.role' => Role::PUBLIC]);
        $this->watch('lists/awesome-things', 10, 900);
        $this->watch('lists/bookmarks', 10, 850)->update(['description' => 'A curated list of tools.']);
        $this->watch('farm/first', 10, 800);
        $this->watch('farm/second', 10, 700);
        $this->watch('solo/engine', 10, 600);

        $this->artisan('weekly:pick')->assertSuccessful();

        $this->assertSame(['farm/first', 'solo/engine'], WeeklyPick::orderBy('position')->pluck('full_name')->all());
    }

    public function test_a_week_is_picked_only_once_and_a_documented_repository_is_not_requested_again(): void
    {
        config(['gitchronicle.role' => Role::PUBLIC]);
        $this->watch('owner/known', 10, 500);
        $this->watch('other/new', 10, 50);
        Repository::factory()->create(['url' => 'https://github.com/owner/known', 'owner' => 'owner', 'name' => 'known']);

        $this->artisan('weekly:pick')->assertSuccessful();
        $this->artisan('weekly:pick')->assertSuccessful();

        $this->assertSame(2, WeeklyPick::count());
        $this->assertNull(WeeklyPick::firstWhere('full_name', 'owner/known')->repository_request_id);
        $this->assertSame(['https://github.com/other/new'], RepositoryRequest::pluck('url')->all());
    }

    public function test_a_full_installation_adds_the_repositories_directly_and_a_worker_does_not_pick(): void
    {
        Bus::fake([ProcessRepository::class]);
        User::factory()->create(['is_admin' => true]);
        $this->watch('owner/one', 10, 90);

        config(['gitchronicle.role' => Role::WORKER]);
        $this->artisan('weekly:pick')->assertFailed();
        $this->assertSame(0, WeeklyPick::count());

        config(['gitchronicle.role' => Role::FULL]);
        $this->artisan('weekly:pick')->assertSuccessful();
        $this->assertTrue(Repository::where('url', 'https://github.com/owner/one')->exists());
        Bus::assertDispatched(ProcessRepository::class);
    }

    public function test_the_page_shows_the_newest_week_and_the_earlier_ones(): void
    {
        $documented = Repository::factory()->create(['url' => 'https://github.com/owner/done', 'owner' => 'owner', 'name' => 'done']);
        WeeklyPick::create(['week_start' => '2026-12-07', 'position' => 1, 'full_name' => 'owner/old', 'url' => 'https://github.com/owner/old', 'stars' => 5, 'growth' => 1]);
        WeeklyPick::create(['week_start' => '2026-12-14', 'position' => 1, 'full_name' => 'owner/done', 'url' => 'https://github.com/owner/done', 'stars' => 900, 'growth' => 300]);
        WeeklyPick::create(['week_start' => '2026-12-14', 'position' => 2, 'full_name' => 'owner/Waiting', 'url' => 'https://github.com/owner/waiting', 'stars' => 800, 'growth' => null]);

        $this->get('/weekly')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('weekly')
            ->where('week', '2026-12-14')
            ->where('weeks', ['2026-12-14', '2026-12-07'])
            ->has('entries', 2)
            ->where('entries.0.full_name', 'owner/done')
            ->where('entries.0.growth', 300)
            ->where('entries.0.repository.id', $documented->id)
            ->where('entries.1.repository', null)
            ->where('entries.1.github_url', 'https://github.com/owner/Waiting'));

        $this->get('/weekly?week=2026-12-07')->assertInertia(fn (Assert $page) => $page->where('week', '2026-12-07')->where('entries.0.full_name', 'owner/old'));
        $this->get('/weekly?week=nonsense')->assertInertia(fn (Assert $page) => $page->where('week', '2026-12-14'));
    }

    public function test_the_page_has_an_empty_state(): void
    {
        $this->get('/weekly')->assertOk()->assertInertia(fn (Assert $page) => $page->where('week', null)->has('entries', 0));
    }

    /**
     * A watched repository with its stars a week ago and today.
     */
    private function watch(string $fullName, int $starsWeekAgo, int $starsToday): WatchedRepository
    {
        $repository = WatchedRepository::factory()->create(['full_name' => $fullName, 'github_created_at' => '2026-01-01 00:00:00']);
        $repository->snapshots()->create(['captured_on' => '2026-12-07', 'stars' => $starsWeekAgo, 'forks' => 0]);
        $repository->snapshots()->create(['captured_on' => '2026-12-14', 'stars' => $starsToday, 'forks' => 0]);

        return $repository;
    }
}
