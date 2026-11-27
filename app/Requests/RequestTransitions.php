<?php

namespace App\Requests;

use App\Enums\RequestState;
use App\Mail\OwnerRequestFinishedMail;
use App\Mail\RequestFinishedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * The state machine of a repository request. Every change of state goes through here, and every change is one
 * conditional UPDATE ("only when the request is still in one of these states"), so two callers that race
 * (two workers claiming the same request, the owner rejecting while a worker claims) cannot both win:
 * the method returns false for the loser.
 *
 *   received → claimed → processing → published
 *                  ↘          ↘
 *                   failed  ←←← (the worker reports it; the owner may retry: back to received)
 *   received | failed → rejected (the owner, with a reason)
 *
 * The mails of an ending (published, failed, rejected) are queued here, in the language of each requester.
 */
final class RequestTransitions
{
    /**
     * After this many releases of the same request it fails instead of waiting again.
     */
    public const MAX_RELEASES = 3;

    /**
     * The worker takes the request: received → claimed. Only one claim can succeed. A claim is a LEASE: it gets a new
     * token (the worker must show it to publish) and a heartbeat time; without heartbeats it is taken back (release()).
     */
    public function claim(RepositoryRequest $request): bool
    {
        return $this->move($request, [RequestState::Received], [
            'state' => RequestState::Claimed,
            'claimed_at' => now(),
            'heartbeat_at' => now(),
            'claim_token' => Str::random(40),
        ]);
    }

    /**
     * Whether $token is the current claim of the request, which is still being worked on.
     */
    public function holds(RepositoryRequest $request, ?string $token): bool
    {
        $request->refresh();

        return $token !== null && in_array($request->state, [RequestState::Claimed, RequestState::Processing], true)
            && $request->claim_token !== null && hash_equals($request->claim_token, $token);
    }

    /**
     * The worker says it is still working: renews the lease. False when the claim is no longer the current one.
     */
    public function heartbeat(RepositoryRequest $request, string $token): bool
    {
        $rows = RepositoryRequest::whereKey($request->getKey())
            ->whereIn('state', [RequestState::Claimed->value, RequestState::Processing->value])
            ->where('claim_token', $token)
            ->update(['heartbeat_at' => now()]);

        return $rows === 1;
    }

    /**
     * Take the lease back (the worker gave it up, or its heartbeat is too old): claimed | processing → received, so
     * another claim can win. Nobody is mailed (the status page simply shows "waiting" again). The third release of the
     * same request ends it as failed instead, with the normal failure mails.
     */
    public function release(RepositoryRequest $request, ?string $onlyIfToken = null): bool
    {
        $query = RepositoryRequest::whereKey($request->getKey())->whereIn('state', [RequestState::Claimed->value, RequestState::Processing->value]);

        if ($onlyIfToken !== null) {
            $query->where('claim_token', $onlyIfToken);
        }

        $rows = $query->update([
            'state' => RequestState::Received->value,
            'claimed_at' => null,
            'heartbeat_at' => null,
            'claim_token' => null,
            'release_count' => DB::raw('release_count + 1'),
            'updated_at' => now(),
        ]);

        $request->refresh();

        if ($rows !== 1) {
            return false;
        }

        Log::info('A request lease was released.', ['request' => $request->id, 'release_count' => $request->release_count]);

        if ($request->release_count >= self::MAX_RELEASES) {
            $this->move($request, [RequestState::Received], [
                'state' => RequestState::Failed,
                'failure_reason' => 'The processing computer stopped three times while working on it.',
                'closed_at' => now(),
            ]);
            $this->announce($request, RequestState::Failed);
        }

        return true;
    }

    /**
     * The worker started the pipeline: claimed → processing.
     */
    public function startProcessing(RepositoryRequest $request): bool
    {
        return $this->move($request, [RequestState::Claimed, RequestState::Processing], ['state' => RequestState::Processing, 'heartbeat_at' => now()]);
    }

    /**
     * The processing failed (the worker's report): claimed | processing → failed, with the reason shown to the requester.
     */
    public function fail(RepositoryRequest $request, string $reason): bool
    {
        $moved = $this->move($request, [RequestState::Claimed, RequestState::Processing], [
            'state' => RequestState::Failed,
            'failure_reason' => mb_substr($reason, 0, 1000),
            'closed_at' => now(),
        ]);

        return $moved && $this->announce($request, RequestState::Failed);
    }

    /**
     * The bundle was imported: received | claimed | processing → published, pointing at the published repository
     * (a request still "received" is published when the owner pushed that repository by hand).
     */
    public function publish(RepositoryRequest $request, Repository $repository): bool
    {
        $moved = $this->move($request, [RequestState::Received, RequestState::Claimed, RequestState::Processing], [
            'state' => RequestState::Published,
            'repository_id' => $repository->id,
            'failure_reason' => null,
            'closed_at' => now(),
        ]);

        return $moved && $this->announce($request, RequestState::Published);
    }

    /**
     * The owner refuses the request: received | failed → rejected, with the reason shown to the requester.
     */
    public function reject(RepositoryRequest $request, string $reason): bool
    {
        $moved = $this->move($request, [RequestState::Received, RequestState::Failed], [
            'state' => RequestState::Rejected,
            'failure_reason' => mb_substr($reason, 0, 1000),
            'closed_at' => now(),
        ]);

        return $moved && $this->announce($request, RequestState::Rejected);
    }

    /**
     * The owner tries a failed request again: failed → received (the worker will claim it).
     */
    public function retry(RepositoryRequest $request): bool
    {
        return $this->move($request, [RequestState::Failed], [
            'state' => RequestState::Received,
            'failure_reason' => null,
            'claimed_at' => null,
            'heartbeat_at' => null,
            'claim_token' => null,
            'release_count' => 0,
            'closed_at' => null,
        ]);
    }

    /**
     * Change the state only while it is one of $from. Returns whether this call changed it; the model is
     * refreshed either way, so the caller sees the real state.
     *
     * @param  list<RequestState>  $from
     * @param  array<string, mixed>  $changes
     */
    private function move(RepositoryRequest $request, array $from, array $changes): bool
    {
        $changes['updated_at'] = now();

        $rows = RepositoryRequest::query()
            ->whereKey($request->getKey())
            ->whereIn('state', array_map(fn (RequestState $state): string => $state->value, $from))
            ->update(array_map(fn (mixed $value): mixed => $value instanceof RequestState ? $value->value : $value, $changes));

        $request->refresh();

        return $rows === 1;
    }

    /**
     * Queue the mails of an ending: each requester in their language, and the owner (published or failed).
     * Always returns true, so a transition can end with `return $moved && $this->announce(...)`.
     */
    private function announce(RepositoryRequest $request, RequestState $outcome): bool
    {
        foreach ($request->subscribers as $subscriber) {
            Mail::to($subscriber->email)->locale($subscriber->locale)->queue(new RequestFinishedMail($request, $outcome->value));
        }

        $owner = config('gitchronicle.requests.owner_address');

        if (filled($owner) && $outcome !== RequestState::Rejected) {
            Mail::to($owner)->queue(new OwnerRequestFinishedMail($request, $outcome->value));
        }

        return true;
    }
}
