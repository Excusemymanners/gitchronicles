<?php

namespace App\Console\Commands;

use App\Models\SyncPublication;
use App\Support\Role;
use App\Sync\SyncClient;
use App\Sync\SyncFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Worker only: what the public server has published, what waits there, and what this computer is doing for it.
 */
#[Signature('public:status')]
#[Description('Show what the public server has and what is waiting (worker only)')]
class PublicStatus extends Command
{
    public function handle(SyncClient $client): int
    {
        if (! Role::isWorker()) {
            $this->components->error('public:status works only with GITCHRONICLE_ROLE=worker.');

            return self::FAILURE;
        }

        try {
            $published = $client->repositories();
            $waiting = $client->requests('received');
        } catch (SyncFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('<fg=white;options=bold>Published on the public server</>', (string) count($published));

        foreach ($published as $repository) {
            $this->components->twoColumnDetail($repository['full_name'], substr((string) $repository['last_sha'], 0, 7));
        }

        $this->components->twoColumnDetail('<fg=white;options=bold>Waiting for this computer</>', (string) count($waiting));

        foreach ($waiting as $request) {
            $this->components->twoColumnDetail($request['full_name'], 'received '.$request['created_at']);
        }

        $mine = SyncPublication::with('repository')->latest('id')->limit(20)->get();
        $this->components->twoColumnDetail('<fg=white;options=bold>Taken by this computer</>', (string) $mine->count());

        foreach ($mine as $publication) {
            $this->components->twoColumnDetail(
                $publication->repository ? "{$publication->repository->owner}/{$publication->repository->name}" : "request {$publication->remote_request_id}",
                $publication->state.($publication->error ? ': '.$publication->error : ''),
            );
        }

        return self::SUCCESS;
    }
}
