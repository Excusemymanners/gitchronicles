<?php

namespace App\Http\Controllers;

use App\Enums\RequestState;
use App\Http\Requests\SubmitRepositoryRequest;
use App\Models\RepositoryRequest;
use App\Requests\SubmitRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public server's "Request a repository": the form's submission and the status page of one request.
 * Both exist only in the public role (route middleware "role:public").
 */
class RequestController extends Controller
{
    /**
     * The form. A bot (it filled the hidden field) is answered like a person but nothing is created.
     * A repository that is already published opens its page; everything else goes to the status page.
     */
    public function store(SubmitRepositoryRequest $request, SubmitRequest $submit): RedirectResponse
    {
        if ($request->isBot()) {
            Inertia::flash('success', __('requests.flash.sent'));

            return redirect()->route('home');
        }

        $result = $submit->handle(
            url: $request->validated('url'),
            email: $request->validated('email'),
            note: $request->validated('note'),
            locale: app()->getLocale(),
            ip: (string) $request->ip(),
        );

        if ($result['repository'] !== null) {
            Inertia::flash('info', __('requests.flash.already_published'));

            return redirect()->route('repositories.show', $result['repository']);
        }

        Inertia::flash('success', __('requests.flash.sent'));

        return redirect()->route('requests.show', $result['request']->token);
    }

    /**
     * The status page, at an address only the requester has (the token is in their mail). It says honestly what is
     * happening: "waiting for the processing computer to come online" while the request is only received.
     * It never shows an email address.
     */
    public function show(string $token): Response
    {
        $request = RepositoryRequest::with('repository')->where('token', $token)->firstOrFail();

        $page = Inertia::render('requests/show', [
            'request' => [
                'full_name' => $request->fullName(),
                'url' => $request->url,
                'state' => $request->state->value,
                'state_label' => $request->state->label(),
                'reason' => in_array($request->state, [RequestState::Failed, RequestState::Rejected], true) ? $request->failure_reason : null,
                'is_open' => ! $request->state->isClosed(),
                'created_at' => $request->created_at->toIso8601String(),
                'closed_at' => $request->closed_at?->toIso8601String(),
                'repository_path' => $request->repository === null ? null : route('repositories.show', $request->repository, absolute: false),
            ],
        ]);

        $response = $page->toResponse(request());
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
