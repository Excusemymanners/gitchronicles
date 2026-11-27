<?php

namespace App\Models;

use Database\Factories\RequestSubscriberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person who asked for a repository: their email address (shown only to the admin, never sent anywhere
 * but to them), the language their mails are written in, and the hashed address they came from (for the
 * daily limit). The rows are deleted with the request, 30 days after it was closed.
 */
#[Fillable(['email', 'locale', 'ip_hash'])]
class RequestSubscriber extends Model
{
    /** @use HasFactory<RequestSubscriberFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<RepositoryRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(RepositoryRequest::class, 'repository_request_id');
    }
}
