<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Repository requests (public server)
    |--------------------------------------------------------------------------
    |
    | The messages of the "Request a repository" form, the limits, the states and the mails
    | (App\Requests, App\Mail, App\Http\Controllers\RequestController).
    |
    */

    'state' => [
        'received' => 'Waiting for the processing computer',
        'claimed' => 'Picked up',
        'processing' => 'Being processed',
        'published' => 'Published',
        'failed' => 'Failed',
        'rejected' => 'Rejected',
    ],

    'errors' => [
        'not_found' => 'GitHub has no public repository with this address.',
        'github_unavailable' => 'GitHub cannot be reached right now. Please try again in a few minutes.',
        'fork' => 'This repository is a fork. Request the original repository instead.',
        'too_large' => 'This repository is larger than the :limit MB this site accepts.',
        'invalid_email' => 'Enter an email address we can write to.',
    ],

    'limits' => [
        'site' => 'The site has reached today\'s limit of requests. Please try again tomorrow.',
        'ip' => 'You have already sent the requests one visitor may send in a day. Please try again tomorrow.',
        'email' => 'This email address has already asked for the repositories it may ask for in a day. Please try again tomorrow.',
    ],

    'flash' => [
        'sent' => 'Request sent. We wrote to your email address with the link to follow it.',
        'joined' => 'This repository is already requested. We added you to the people we tell when it is ready.',
        'already_published' => 'This repository is already published.',
        'rejected' => 'Request rejected.',
        'retried' => 'The request will be tried again.',
    ],

    'mail' => [
        'status_link' => 'Follow the request here: :url',

        'received' => [
            'subject' => 'We received your request for :repository',
            'intro' => 'We received your request to document :repository.',
            'joined' => 'Someone already asked for :repository, so we added you to the people we tell when it is ready.',
            'waiting' => 'The repository is processed on the owner\'s own computer, so it starts when that computer is switched on. We will write to you again when it is published or if it fails.',
        ],

        'new' => [
            'subject' => 'New repository request: :repository',
            'intro' => 'New repository request: :repository, from :email.',
            'note' => 'Note: :note',
            'admin' => 'All requests: :url',
        ],

        'finished' => [
            'subject_published' => ':repository is ready',
            'subject_failed' => 'We could not document :repository',
            'subject_rejected' => 'Your request for :repository was declined',
            'published' => ':repository is documented and published.',
            'open' => 'Open it here: :url',
            'failed' => 'We could not document :repository.',
            'rejected' => 'Your request for :repository was declined.',
            'reason' => 'Reason: :reason',
        ],

        'ready' => [
            'preheader' => ':repository is documented and waiting for you.',
            'badge' => 'Ready',
            'heading' => 'Your repository is ready',
            'intro' => 'We have finished reading and documenting the repository. Its history, architecture and diagrams are waiting for you.',
            'button' => 'Open the repository',
            'fallback' => 'If the button does not work, copy the link into your browser:',
            'footer' => 'You are getting this e-mail because you asked GitChronicle to document this repository.',
        ],

        'owner_finished' => [
            'subject_published' => 'Published: :repository',
            'subject_failed' => 'Failed: :repository',
            'published' => ':repository was processed and published to the public server.',
            'failed' => ':repository failed.',
        ],
    ],

    'admin' => [
        'reject_default' => 'The owner declined this request.',
    ],

];
