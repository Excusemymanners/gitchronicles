<?php

namespace App\Sync;

use App\Actions\AddRepository;
use App\Actions\ReprocessRepository;
use App\Actions\UpdateRepository;
use App\Enums\ProcessingTrigger;
use App\Enums\RepositoryStatus;
use App\Git\RemoteHead;
use App\Jobs\PublishStaticSite;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Models\User;
use App\Support\GitHubUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What `php artisan public:pull` does with PUBLIC_TARGET=vercel: the requests are Issues of the owner's private
 * requests repository (GitHubIssues), and this computer is the only worker. Once per run:
 *
 * 1. the leases: Vercel has no scheduler, so nobody else frees a forgotten claim. A claim is a comment with a random
 *    token ("gitchronicle:lease"); while this computer works on it, it adds a heartbeat comment at most once an hour.
 *    A request held by this computer is looked at again (it may have finished while the computer was off); a claim
 *    with no lease or heartbeat comment for lease_hours (6) that this computer does not hold goes back to "received";
 * 2. every "received" issue is claimed (label "claimed" + the lease comment) and its repository starts through the
 *    normal pipeline, as with the live server (PullRequests); the label becomes "processing". A repository this
 *    computer already has is updated first when GitHub has newer commits (the incremental update), so the published
 *    pages are those of the newest commit; otherwise it is published as it is. An issue of the form
 *    (anyone with a GitHub account can open one) counts against the daily limits the function applies otherwise:
 *    REQUESTS_PER_DAY for the site and REQUESTS_PER_EMAIL_PER_DAY per GitHub account; one over a limit waits, with
 *    a comment, until the next day;
 * 3. a publication whose export or deploy failed is queued again.
 *
 * When everything is finished, PublicationCoordinator queues PublishStaticSite (export, deploy, issue, mails).
 */
final class IssueRequests
{
    private const HEARTBEAT_EVERY_MINUTES = 60;

    public function __construct(
        private readonly GitHubIssues $issues,
        private readonly IssueOutcome $outcome,
        private readonly AddRepository $addRepository,
        private readonly ReprocessRepository $reprocess,
        private readonly UpdateRepository $update,
        private readonly PublicationCoordinator $coordinator,
    ) {}

    /**
     * @return array{claimed: int, released: int, retried: int}
     *
     * @throws SyncFailed when GitHub cannot be asked
     */
    public function run(): array
    {
        // The labels are made once (the first run on a new requests repository), then checked once a day.
        if (! Cache::has('static-site:labels')) {
            $this->issues->ensureLabels();
            Cache::put('static-site:labels', true, now()->addDay());
        }

        $released = $this->keepLeases();
        $claimed = 0;

        foreach ($this->issues->inState('received') as $issue) {
            $number = (int) $issue['number'];

            if (! $this->withinLimits($issue)) {
                continue;
            }

            $token = bin2hex(random_bytes(16));

            $this->issues->setState($number, 'claimed');
            $this->issues->comment($number, "<!-- gitchronicle:lease {$token} -->\nClaimed by the owner's computer on ".now()->toIso8601String().'.');
            $claimed++;

            $this->start($issue, $token);
        }

        return ['claimed' => $claimed, 'released' => $released, 'retried' => $this->retryPublishing()];
    }

    /**
     * Whether a request may be claimed today. Only the issues of the form are counted (the function already limited
     * its own): at most per_day for the site and per_email_per_day per GitHub account, counted when claimed. One
     * over a limit stays "received" and is told once a day why it waits.
     *
     * @param  array<string, mixed>  $issue
     */
    private function withinLimits(array $issue): bool
    {
        if ((GitHubIssues::readBody($issue['body'] ?? null)['form'] ?? false) !== true) {
            return true;
        }

        $day = now()->toDateString();
        $author = mb_strtolower((string) ($issue['user']['login'] ?? ''));
        $siteKey = "requests:form:{$day}";
        $authorKey = "requests:form:{$day}:{$author}";

        if ((int) Cache::get($siteKey, 0) >= (int) config('gitchronicle.requests.per_day')
            || (int) Cache::get($authorKey, 0) >= (int) config('gitchronicle.requests.per_email_per_day')) {
            if (Cache::add("requests:form:waiting:{$day}:{$issue['number']}", true, now()->addDays(2))) {
                $this->issues->comment((int) $issue['number'], "Today's limit of requests is reached: this one waits until tomorrow, nothing else to do.");
            }

            return false;
        }

        Cache::put($siteKey, (int) Cache::get($siteKey, 0) + 1, now()->addDays(2));
        Cache::put($authorKey, (int) Cache::get($authorKey, 0) + 1, now()->addDays(2));

        return true;
    }

    /**
     * Step 1: renew the claims this computer holds, take back the forgotten ones. Returns how many went back.
     */
    private function keepLeases(): int
    {
        $released = 0;
        $held = [];

        foreach (['claimed', 'processing'] as $state) {
            foreach ($this->issues->inState($state) as $issue) {
                $number = (int) $issue['number'];
                $lease = $this->leaseOf($issue);
                $held[] = $number;

                $publication = SyncPublication::with('repository')->where('remote_request_id', $number)->first();
                $mine = $publication !== null && $lease['token'] !== null && $publication->claim_token === $lease['token']
                    && $publication->repository !== null && in_array($publication->state, ['processing', 'pushing', 'push_failed'], true);

                if ($mine) {
                    if ($lease['last']->lt(now()->subMinutes(self::HEARTBEAT_EVERY_MINUTES))) {
                        $this->issues->comment($number, "<!-- gitchronicle:heartbeat {$lease['token']} -->\nStill working on it (".now()->toIso8601String().').');
                    }

                    $this->coordinator->check($publication->repository);

                    continue;
                }

                if ($lease['last']->lt(now()->subHours(max(1, (int) config('gitchronicle.static_site.lease_hours'))))) {
                    $this->issues->setState($number, 'received');
                    $this->issues->comment($number, "<!-- gitchronicle:released {$lease['token']} -->\nNo heartbeat since {$lease['last']->toIso8601String()}: the request waits again.");
                    $publication?->update(['state' => 'abandoned', 'error' => 'The claim was taken back after its lease ran out.']);
                    $released++;
                }
            }
        }

        SyncPublication::whereIn('state', ['processing', 'pushing', 'push_failed'])
            ->whereNotIn('remote_request_id', $held)
            ->update(['state' => 'abandoned', 'error' => 'The issue is no longer claimed by this computer.']);

        return $released;
    }

    /**
     * The current lease of an issue: the token of its newest claim comment and the time of the newest claim or
     * heartbeat comment with that token (the issue's own update time when it has none).
     *
     * @param  array<string, mixed>  $issue
     * @return array{token: ?string, last: Carbon}
     */
    private function leaseOf(array $issue): array
    {
        $token = null;
        $last = Carbon::parse((string) ($issue['updated_at'] ?? $issue['created_at'] ?? now()->toIso8601String()));

        foreach ($this->issues->comments((int) $issue['number']) as $comment) {
            $body = (string) ($comment['body'] ?? '');

            if (preg_match('/<!-- gitchronicle:lease ([a-f0-9]{32}) -->/', $body, $match) === 1) {
                $token = $match[1];
                $last = Carbon::parse((string) $comment['created_at']);
            } elseif ($token !== null && str_contains($body, "<!-- gitchronicle:heartbeat {$token} -->")) {
                $last = Carbon::parse((string) $comment['created_at']);
            }
        }

        return ['token' => $token, 'last' => $last];
    }

    /**
     * Step 2 for one claimed issue: add the repository (or take the one this computer has), remember the request and
     * label it "processing". A problem here ends the request as failed.
     *
     * @param  array<string, mixed>  $issue
     */
    private function start(array $issue, string $token): void
    {
        $number = (int) $issue['number'];

        try {
            $data = GitHubIssues::readBody($issue['body'] ?? null);

            if ($data === null || ! is_string($data['url'] ?? null) || GitHubUrl::parse(GitHubUrl::normalize($data['url'])) === null) {
                throw new SyncFailed('The issue has no valid GitHub repository link (https://github.com/owner/name).');
            }

            $owner = User::where('is_admin', true)->orderBy('id')->first() ?? User::orderBy('id')->first();

            if ($owner === null) {
                throw new SyncFailed('This computer has no account to own the repository: create one and run users:admin.');
            }

            $url = GitHubUrl::normalize($data['url']);
            $existing = Repository::firstWhere('url', $url);
            $repository = $existing ?? $this->addRepository->handle($owner, $url);

            if ($existing !== null && $existing->status === RepositoryStatus::Failed) {
                $this->reprocess->handle($existing);
            }

            SyncPublication::updateOrCreate(['remote_request_id' => $number], ['repository_id' => $repository->id, 'state' => 'processing', 'error' => null, 'claim_token' => $token]);
            $this->issues->setState($number, 'processing');

            if ($existing !== null && $existing->status === RepositoryStatus::Ready) {
                $remoteSha = RemoteHead::of($existing->url);

                if ($remoteSha !== null && $remoteSha !== $existing->last_sha) {
                    // Newer commits on GitHub: the incremental update runs first; its end publishes it.
                    $this->update->handle($existing, ProcessingTrigger::Manual);
                } else {
                    // Nothing will run for it: its README pictures step ended long ago, so do not wait for it.
                    Cache::put("publication:pictures:{$repository->id}:{$repository->last_sha}", true, now()->addDays(2));
                }
            }

            $this->coordinator->check($repository->fresh());
        } catch (Throwable $exception) {
            Log::warning('A claimed request could not be started.', ['issue' => $number, 'message' => $exception->getMessage()]);
            SyncPublication::updateOrCreate(['remote_request_id' => $number], ['state' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 500), 'claim_token' => $token]);
            $this->outcome->failed($number, $exception instanceof SyncFailed ? $exception->getMessage() : 'The repository could not be added.');
        }
    }

    /**
     * Step 3: an export or deploy that failed (or stopped with the computer) is queued again.
     */
    private function retryPublishing(): int
    {
        $retried = 0;

        foreach (SyncPublication::where('state', 'push_failed')->orWhere(fn ($query) => $query->where('state', 'pushing')->where('updated_at', '<', now()->subMinutes(30)))->get() as $publication) {
            $publication->update(['state' => 'pushing']);
            PublishStaticSite::dispatch($publication->id);
            $retried++;
        }

        return $retried;
    }
}
