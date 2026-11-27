<?php

namespace App\Console\Commands;

use App\Enums\RequestState;
use App\Models\RepositoryRequest;
use App\Requests\RequestTransitions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Public server: a claim is a lease. A claimed or processing request whose heartbeat is older than
 * REQUEST_CLAIM_TIMEOUT_HOURS (6) goes back to "received" (logged, nobody mailed: the status page shows "waiting" again);
 * the third release of the same request ends it as failed. Scheduled every 10 minutes.
 */
#[Signature('public:release-stale')]
#[Description('Give back the requests whose worker stopped sending heartbeats')]
class PublicReleaseStale extends Command
{
    public function handle(RequestTransitions $transitions): int
    {
        $limit = now()->subHours((int) config('gitchronicle.requests.claim_timeout_hours'));
        $released = 0;

        $stale = RepositoryRequest::whereIn('state', [RequestState::Claimed->value, RequestState::Processing->value])
            ->where(fn ($query) => $query->where('heartbeat_at', '<', $limit)->orWhere(fn ($inner) => $inner->whereNull('heartbeat_at')->where('claimed_at', '<', $limit)))
            ->get();

        foreach ($stale as $request) {
            $released += $transitions->release($request) ? 1 : 0;
        }

        $this->components->info("Released {$released} stale request(s).");

        return self::SUCCESS;
    }
}
