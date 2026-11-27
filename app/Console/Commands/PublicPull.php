<?php

namespace App\Console\Commands;

use App\Support\Role;
use App\Sync\PullRequests;
use App\Sync\SyncClient;
use App\Sync\SyncFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Worker only: take the repository requests of the public server and start processing them.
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
}
