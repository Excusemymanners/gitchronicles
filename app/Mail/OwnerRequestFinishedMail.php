<?php

namespace App\Mail;

use App\Enums\RequestState;
use App\Models\RepositoryRequest;

/**
 * To the owner when a request is published or failed. English, like NewRequestMail.
 */
class OwnerRequestFinishedMail extends PlainMail
{
    public function __construct(RepositoryRequest $repositoryRequest, public string $outcome)
    {
        parent::__construct($repositoryRequest);
        $this->locale('en');
    }

    protected function subjectLine(): string
    {
        return __("requests.mail.owner_finished.subject_{$this->outcome}", ['repository' => $this->repositoryRequest->fullName()]);
    }

    protected function lines(): array
    {
        $repository = $this->repositoryRequest;

        return array_values(array_filter([
            __("requests.mail.owner_finished.{$this->outcome}", ['repository' => $repository->fullName()]),
            $this->outcome === RequestState::Failed->value && filled($repository->failure_reason) ? __('requests.mail.finished.reason', ['reason' => $repository->failure_reason]) : null,
            __('requests.mail.new.admin', ['url' => route('admin.requests')]),
        ]));
    }
}
