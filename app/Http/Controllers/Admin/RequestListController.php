<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RequestState;
use App\Http\Controllers\Controller;
use App\Models\RepositoryRequest;
use App\Requests\RequestTransitions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The owner's list of repository requests on the public server (administrators only): who asked for what,
 * the state of each, and two actions: reject a request (with a reason the requester is told) and retry a failed one.
 * This is the only place where requesters' email addresses are shown.
 */
class RequestListController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->is_admin, 403);

        $requests = RepositoryRequest::with(['subscribers', 'repository'])->latest('id')->limit(200)->get();

        return Inertia::render('admin/requests', [
            'requests' => $requests->map(fn (RepositoryRequest $item): array => [
                'id' => $item->id,
                'full_name' => $item->fullName(),
                'url' => $item->url,
                'state' => $item->state->value,
                'state_label' => $item->state->label(),
                'note' => $item->note,
                'reason' => $item->failure_reason,
                'emails' => $item->subscribers->pluck('email')->unique()->values()->all(),
                'created_at' => $item->created_at->toIso8601String(),
                'closed_at' => $item->closed_at?->toIso8601String(),
                'repository_path' => $item->repository === null ? null : route('repositories.show', $item->repository, absolute: false),
                'token' => $item->token,
                'can_reject' => in_array($item->state, [RequestState::Received, RequestState::Failed], true),
                'can_retry' => $item->state === RequestState::Failed,
            ])->all(),
        ]);
    }

    public function reject(Request $request, RepositoryRequest $repositoryRequest, RequestTransitions $transitions): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $reason = trim((string) $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? '');

        if ($transitions->reject($repositoryRequest, $reason !== '' ? $reason : __('requests.admin.reject_default'))) {
            Inertia::flash('success', __('requests.flash.rejected'));
        }

        return back();
    }

    public function retry(Request $request, RepositoryRequest $repositoryRequest, RequestTransitions $transitions): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        if ($transitions->retry($repositoryRequest)) {
            Inertia::flash('success', __('requests.flash.retried'));
        }

        return back();
    }
}
