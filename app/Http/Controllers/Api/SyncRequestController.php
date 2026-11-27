<?php

namespace App\Http\Controllers\Api;

use App\Enums\RequestState;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Requests\RequestTransitions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The requests half of the sync API: the worker lists the requests that wait, claims one (exactly one caller wins),
 * and reports that it is processing or failed. Requesters' email addresses never leave the public server.
 */
class SyncRequestController extends Controller
{
    /**
     * GET /api/sync/requests?state=received
     */
    public function index(Request $request): JsonResponse
    {
        $state = RequestState::tryFrom((string) $request->query('state', RequestState::Received->value));

        abort_if($state === null, 422, 'Unknown state.');

        return response()->json([
            'requests' => RepositoryRequest::where('state', $state->value)->orderBy('id')->limit(100)->get()->map(fn (RepositoryRequest $item) => $this->present($item))->all(),
        ]);
    }

    /**
     * POST /api/sync/requests/{id}/claim: 200 for the one caller that got it, 409 for the others.
     */
    public function claim(RepositoryRequest $repositoryRequest, RequestTransitions $transitions): JsonResponse
    {
        if (! $transitions->claim($repositoryRequest)) {
            return response()->json(['message' => 'The request was already taken.', 'state' => $repositoryRequest->state->value], 409);
        }

        return response()->json(['request' => $this->present($repositoryRequest), 'claim_token' => $repositoryRequest->claim_token]);
    }

    /**
     * POST /api/sync/requests/{id}/state with state "processing", or "failed" and a reason.
     */
    public function state(Request $request, RepositoryRequest $repositoryRequest, RequestTransitions $transitions): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'in:processing,failed'],
            'reason' => ['required_if:state,failed', 'nullable', 'string', 'max:1000'],
            'claim_token' => ['nullable', 'string'],
        ]);

        if (isset($data['claim_token']) && ! $transitions->holds($repositoryRequest, $data['claim_token'])) {
            return response()->json(['message' => 'This claim is no longer current.'], 409);
        }

        $moved = $data['state'] === 'processing'
            ? $transitions->startProcessing($repositoryRequest)
            : $transitions->fail($repositoryRequest, (string) $data['reason']);

        if (! $moved) {
            return response()->json(['message' => 'That change is not possible now.', 'state' => $repositoryRequest->state->value], 409);
        }

        return response()->json(['request' => $this->present($repositoryRequest)]);
    }

    /**
     * POST /api/sync/requests/{id}/heartbeat: the worker is still working on it (renews the lease).
     * 409 when the claim was taken over, so the worker stops.
     */
    public function heartbeat(Request $request, RepositoryRequest $repositoryRequest, RequestTransitions $transitions): JsonResponse
    {
        $token = (string) $request->validate(['claim_token' => ['required', 'string']])['claim_token'];

        return $transitions->heartbeat($repositoryRequest, $token)
            ? response()->json(['ok' => true])
            : response()->json(['message' => 'This claim is no longer current.'], 409);
    }

    /**
     * POST /api/sync/requests/{id}/release: the worker gives the request back.
     */
    public function release(Request $request, RepositoryRequest $repositoryRequest, RequestTransitions $transitions): JsonResponse
    {
        $token = (string) $request->validate(['claim_token' => ['required', 'string']])['claim_token'];

        return $transitions->release($repositoryRequest, $token)
            ? response()->json(['ok' => true])
            : response()->json(['message' => 'This claim is no longer current.'], 409);
    }

    /**
     * GET /api/sync/repositories: what the public server has published (for `public:status`).
     */
    public function repositories(): JsonResponse
    {
        return response()->json([
            'repositories' => Repository::orderBy('id')->get(['id', 'owner', 'name', 'last_sha', 'updated_at'])->map(fn (Repository $repository) => [
                'id' => $repository->id,
                'full_name' => "{$repository->owner}/{$repository->name}",
                'last_sha' => $repository->last_sha,
                'updated_at' => $repository->updated_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(RepositoryRequest $request): array
    {
        return [
            'id' => $request->id,
            'owner' => $request->owner,
            'name' => $request->name,
            'full_name' => $request->fullName(),
            'url' => $request->url,
            'note' => $request->note,
            'state' => $request->state->value,
            'created_at' => $request->created_at->toIso8601String(),
            // The lease token is shown only for a request somebody holds: the (authenticated) worker asks for these
            // when it starts, to resume or release them.
            'claim_token' => in_array($request->state, [RequestState::Claimed, RequestState::Processing], true) ? $request->claim_token : null,
        ];
    }
}
