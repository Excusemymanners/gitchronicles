<?php

namespace App\Mail;

use App\Enums\RequestState;
use App\Models\RepositoryRequest;
use Illuminate\Mail\Mailables\Content;

/**
 * To a requester when their request reached an end: the repository is published (with its link), failed
 * (with the reason) or was rejected by the owner (with the reason).
 */
class RequestFinishedMail extends PlainMail
{
    public function __construct(RepositoryRequest $repositoryRequest, public string $outcome)
    {
        parent::__construct($repositoryRequest);
    }

    /**
     * A published repository gets the HTML mail in the app's colours, with a button to its page
     * (mail.repository-ready); the plain text stays beside it. The other outcomes stay plain text.
     */
    public function content(): Content
    {
        $repository = $this->repositoryRequest;

        if ($this->outcome !== RequestState::Published->value || $repository->repository === null) {
            return parent::content();
        }

        return ReadyMailView::content($repository->fullName(), route('repositories.show', $repository->repository), $this->lines());
    }

    protected function subjectLine(): string
    {
        return __("requests.mail.finished.subject_{$this->outcome}", ['repository' => $this->repositoryRequest->fullName()]);
    }

    protected function lines(): array
    {
        $repository = $this->repositoryRequest;

        if ($this->outcome === RequestState::Published->value && $repository->repository !== null) {
            return [
                __('requests.mail.finished.published', ['repository' => $repository->fullName()]),
                __('requests.mail.finished.open', ['url' => route('repositories.show', $repository->repository)]),
            ];
        }

        return array_values(array_filter([
            __("requests.mail.finished.{$this->outcome}", ['repository' => $repository->fullName()]),
            filled($repository->failure_reason) ? __('requests.mail.finished.reason', ['reason' => $repository->failure_reason]) : null,
            __('requests.mail.status_link', ['url' => route('requests.show', $repository->token)]),
        ]));
    }
}
