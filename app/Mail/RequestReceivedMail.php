<?php

namespace App\Mail;

use App\Models\RepositoryRequest;

/**
 * To the requester, right after the form: the request arrived, and the link to follow it.
 */
class RequestReceivedMail extends PlainMail
{
    public function __construct(RepositoryRequest $repositoryRequest, public bool $joinedExisting = false)
    {
        parent::__construct($repositoryRequest);
    }

    protected function subjectLine(): string
    {
        return __('requests.mail.received.subject', ['repository' => $this->repositoryRequest->fullName()]);
    }

    protected function lines(): array
    {
        return [
            __($this->joinedExisting ? 'requests.mail.received.joined' : 'requests.mail.received.intro', ['repository' => $this->repositoryRequest->fullName()]),
            __('requests.mail.received.waiting'),
            __('requests.mail.status_link', ['url' => route('requests.show', $this->repositoryRequest->token)]),
        ];
    }
}
