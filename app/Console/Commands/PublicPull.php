<?php

namespace App\Console\Commands;

use App\Support\Role;
use App\Sync\GitHubIssues;
use App\Sync\IssueRequests;
use App\Sync\PublicationCoordinator;
use App\Sync\PullRequests;
use App\Sync\SyncClient;
use App\Sync\SyncFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Worker only: take the repository requests of the public server and start processing them. With PUBLIC_TARGET=vercel
 * the requests are Issues of the owner's private requests repository instead (IssueRequests).
 *
 *     php artisan public:pull
 *
 * It runs by itself every 5 minutes while the scheduler runs (`composer run dev` starts it, and runs this once at
 * start), so the owner's computer picks up requests whenever it is switched on.
 */
#[Signature('public:pull')]
#[Description('Claim the waiting requests of the public server and process them (worker only)')]
class PublicPull extends Command
{
    public function handle(SyncClient $client, PullRequests $pull): int
    {
        if (! Role::isWorker()) {
            $this->components->warn('public:pull works only with GITCHRONICLE_ROLE=worker.');

            return self::SUCCESS;
        }

        if (PublicationCoordinator::targetsVercel()) {
            return $this->pullIssues(app(GitHubIssues::class), app(IssueRequests::class));
        }

        if (! $client->isConfigured()) {
            $this->components->warn('SYNC_SERVER_URL and SYNC_TOKEN are not set: nothing to pull.');

            return self::SUCCESS;
        }

        try {
            $result = $pull->run();
        } catch (SyncFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Claimed {$result['claimed']} request(s), queued {$result['retried']} upload(s) again.");

        return self::SUCCESS;
    }

    /**
     * PUBLIC_TARGET=vercel: the requests are Issues of the owner's private requests repository (IssueRequests).
     */
    private function pullIssues(GitHubIssues $issues, IssueRequests $requests): int
    {
        if (! $issues->isConfigured()) {
            $this->components->warn('GITHUB_REQUESTS_REPO and GITHUB_REQUESTS_TOKEN are not set: nothing to pull.');

            return self::SUCCESS;
        }

        try {
            $result = $requests->run();
        } catch (SyncFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Claimed {$result['claimed']} request(s), took back {$result['released']} forgotten claim(s), queued {$result['retried']} publication(s) again.");

        return self::SUCCESS;
    }
}
