<?php

namespace App\Enums;

/**
 * The state of a repository request on the public server:
 *
 * received → claimed (the owner's computer took it) → processing → published | failed.
 * The owner may also reject a request (Rejected) and retry a failed one (back to Received).
 */
enum RequestState: string
{
    case Received = 'received';
    case Claimed = 'claimed';
    case Processing = 'processing';
    case Published = 'published';
    case Failed = 'failed';
    case Rejected = 'rejected';

    /**
     * Whether the request reached an end: nothing happens to it any more unless the owner retries it.
     */
    public function isClosed(): bool
    {
        return in_array($this, [self::Published, self::Failed, self::Rejected], true);
    }

    /**
     * The label shown to the requester.
     */
    public function label(): string
    {
        return __('requests.state.'.$this->value);
    }
}
