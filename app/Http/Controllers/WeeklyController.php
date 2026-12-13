<?php

namespace App\Http\Controllers;

use App\Http\Resources\RepositoryCardResource;
use App\Models\Repository;
use App\Models\WeeklyPick;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public „Top săptămânal” page: the ten repositories of one week (App\Weekly\WeeklyTop), the newest week unless
 * ?week=YYYY-MM-DD names another, with the list of earlier weeks.
 *
 * A place shows what the ranking said that week; when GitChronicle documents the repository, the place also carries
 * its card (languages, numbers, chapters) and links to it, otherwise the state of its request.
 */
class WeeklyController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $weeks = WeeklyPick::query()->select('week_start')->distinct()->orderByDesc('week_start')
            ->pluck('week_start')
            ->map(fn (CarbonImmutable $week): string => $week->toDateString())
            ->values();

        $asked = $request->string('week')->toString();
        $week = $weeks->contains($asked) ? $asked : $weeks->first();

        $picks = $week === null ? collect() : WeeklyPick::with('repositoryRequest')->whereDate('week_start', $week)->orderBy('position')->get();

        $repositories = RepositoryCardResource::withFacts(Repository::query()->whereIn('url', $picks->pluck('url')))->get();
        $cards = collect(RepositoryCardResource::cards($repositories))->keyBy('id');
        $byUrl = $repositories->keyBy('url');

        return Inertia::render('weekly', [
            'week' => $week,
            'weeks' => $weeks,
            'entries' => $picks->map(function (WeeklyPick $pick) use ($byUrl, $cards): array {
                $repository = $byUrl->get($pick->url);

                return [
                    'position' => $pick->position,
                    'full_name' => $pick->full_name,
                    'github_url' => "https://github.com/{$pick->full_name}",
                    'description' => $pick->description,
                    'language' => $pick->language,
                    'stars' => $pick->stars,
                    'growth' => $pick->growth,
                    'repository' => $repository === null ? null : $cards->get($repository->id),
                    // Without a documented copy: how far its request got ('received', 'processing', 'failed', …), or null.
                    'request_state' => $repository === null ? $pick->repositoryRequest?->state->value : null,
                ];
            })->values(),
        ]);
    }
}
