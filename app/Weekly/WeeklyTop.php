<?php

namespace App\Weekly;

use App\Actions\AddRepository;
use App\Discover\Leaderboard;
use App\Discover\LeaderboardEntry;
use App\Enums\DiscoverPeriod;
use App\FrontDoor\RepositoryLookup;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\User;
use App\Models\WeeklyPick;
use App\Support\GitHubUrl;
use App\Support\Role;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The „Top săptămânal” (weekly top): the repositories that gained the most stars in the last 7 days, taken from the
 * „Descoperă” ranking (App\Discover\Leaderboard), are written down for the week and sent to be documented.
 *
 * A repository is skipped, and the next one in the ranking takes its place, when GitHub does not know it any more, when
 * it is a fork, or when it is larger than REQUEST_MAX_REPO_MB (the same rules as the public request form). So that the top
 * is about code worth documenting, an „awesome” list of links is skipped too, and an owner gets one place at most (the
 * accounts that push many repositories up the ranking at once would otherwise fill it). How each one
 * is sent depends on the role:
 * - on the public server it becomes a repository request (without an email to tell), which the worker pulls, processes
 *   and publishes like any other;
 * - on a full installation it is added directly for the first administrator (AddRepository).
 * A repository GitChronicle already documents is listed without being sent again.
 *
 * A week is picked once: picking it again returns what was written the first time.
 */
final class WeeklyTop
{
    public const SIZE = 10;

    public function __construct(
        private readonly Leaderboard $leaderboard,
        private readonly RepositoryLookup $lookup,
        private readonly AddRepository $addRepository,
    ) {}

    /**
     * The Monday of the week $day belongs to.
     */
    public static function weekOf(CarbonImmutable $day): CarbonImmutable
    {
        return $day->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    /**
     * Pick the top of the week that starts on $week (a Monday).
     *
     * @param  callable(string): void|null  $report  told about every repository taken or skipped
     * @return Collection<int, WeeklyPick>
     */
    public function pick(CarbonImmutable $week, ?callable $report = null, bool $dryRun = false): Collection
    {
        $report ??= fn (string $line) => null;
        $existing = WeeklyPick::whereDate('week_start', $week->toDateString())->orderBy('position')->get();

        if ($existing->isNotEmpty()) {
            $report("The week of {$week->toDateString()} was already picked.");

            return $existing;
        }

        $chosen = [];
        $maxKilobytes = (int) config('gitchronicle.requests.max_repo_mb') * 1024;

        foreach ($this->leaderboard->rank(DiscoverPeriod::Week)->entries as $entry) {
            if (count($chosen) >= self::SIZE) {
                break;
            }

            $owner = strtolower(strstr($entry->repository->full_name, '/', true));
            $skip = in_array($owner, array_map(fn (LeaderboardEntry $taken): string => strtolower(strstr($taken->repository->full_name, '/', true)), $chosen), true)
                ? 'its owner already has a place'
                : $this->reasonToSkip($entry, $maxKilobytes);

            if ($skip !== null) {
                $report("skipped {$entry->repository->full_name}: {$skip}");

                continue;
            }

            $chosen[] = $entry;
            $report('#'.count($chosen)." {$entry->repository->full_name}".($entry->growth === null ? '' : " (+{$entry->growth} stars)"));
        }

        $picks = collect($chosen)->map(fn (LeaderboardEntry $entry, int $index): WeeklyPick => $this->describe($week, $index + 1, $entry));

        // Every place is written together: a week is never left half picked.
        return $dryRun ? $picks : DB::transaction(fn (): Collection => $picks->each(function (WeeklyPick $pick): void {
            $pick->repository_request_id = $this->send($pick->url)?->id;
            $pick->save();
        }));
    }

    /**
     * Why this repository cannot be in the top, or null when it can.
     */
    private function reasonToSkip(LeaderboardEntry $entry, int $maxKilobytes): ?string
    {
        if (self::isLinkList($entry)) {
            return 'a list of links, not code';
        }

        if (Repository::where('url', $entry->repository->canonicalUrl())->exists()) {
            return null;
        }

        [$owner, $name] = explode('/', $entry->repository->full_name, 2);
        $answer = $this->lookup->find($owner, $name);

        return match (true) {
            $answer['state'] === RepositoryLookup::UNAVAILABLE => throw new RuntimeException('GitHub did not answer; the week was not picked, try again later.'),
            $answer['state'] === RepositoryLookup::MISSING => 'GitHub does not know it any more',
            $answer['limits']['is_fork'] ?? false => 'a fork',
            $maxKilobytes > 0 && ($answer['limits']['size_kb'] ?? 0) > $maxKilobytes => 'larger than '.($maxKilobytes / 1024).' MB',
            default => null,
        };
    }

    /**
     * An „awesome-…” repository or one that calls itself a curated list: links to other projects, nothing to document.
     */
    private static function isLinkList(LeaderboardEntry $entry): bool
    {
        $name = strtolower(substr(strrchr($entry->repository->full_name, '/') ?: '', 1));

        return str_starts_with($name, 'awesome') || preg_match('/\bcurated (list|collection)\b/i', (string) $entry->repository->description) === 1;
    }

    private function describe(CarbonImmutable $week, int $position, LeaderboardEntry $entry): WeeklyPick
    {
        return new WeeklyPick([
            'week_start' => $week->toDateString(),
            'position' => $position,
            'full_name' => $entry->repository->full_name,
            'url' => GitHubUrl::normalize($entry->repository->githubUrl()),
            'description' => $entry->repository->description,
            'language' => $entry->repository->language,
            'stars' => $entry->stars,
            'growth' => $entry->growth,
        ]);
    }

    /**
     * Send the repository to be documented, unless GitChronicle already documents it.
     */
    private function send(string $url): ?RepositoryRequest
    {
        if (Repository::where('url', $url)->exists()) {
            return null;
        }

        if (Role::isPublic()) {
            $parts = GitHubUrl::parse($url);

            return RepositoryRequest::where('url', $url)->whereNotIn('state', ['published', 'failed', 'rejected'])->first()
                ?? RepositoryRequest::create(['owner' => $parts['owner'], 'name' => $parts['name'], 'url' => $url, 'note' => 'Top săptămânal']);
        }

        $owner = User::where('is_admin', true)->orderBy('id')->first() ?? User::orderBy('id')->first();

        if ($owner === null) {
            throw new RuntimeException('There is no account to own the repositories: create one and run users:admin.');
        }

        $this->addRepository->handle($owner, $url);

        return null;
    }
}
