<?php

namespace App\Mail;

use App\Models\RepositoryRequest;

/**
 * To the owner, on every new request: who asked for what, with the note, and the link to the admin list.
 * Written in English: it is for the owner, whatever language the requester uses.
 */
class NewRequestMail extends PlainMail
{
    public function __construct(RepositoryRequest $repositoryRequest, public string $requesterEmail, public string $requesterLocale)
    {
        parent::__construct($repositoryRequest);
        $this->locale('en');
    }

    protected function subjectLine(): string
    {
        return __('requests.mail.new.subject', ['repository' => $this->repositoryRequest->fullName()]);
    }

    protected function lines(): array
    {
        return array_values(array_filter([
            __('requests.mail.new.intro', ['repository' => $this->repositoryRequest->fullName(), 'email' => $this->requesterEmail]),
            filled($this->repositoryRequest->note) ? __('requests.mail.new.note', ['note' => $this->repositoryRequest->note]) : null,
            __('requests.mail.new.admin', ['url' => route('admin.requests')]),
        ]));
    }
}
