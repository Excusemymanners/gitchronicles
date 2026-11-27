<?php

namespace App\Models;

use App\Enums\RequestState;
use Database\Factories\RepositoryRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A request for a repository, made on the public server through the form. It is created by
 * App\Requests\SubmitRequest and moved on only by App\Requests\RequestTransitions.
 *
 * "token" is the unguessable part of the address of its status page. The requesters (the first one and the
 * ones who asked for the same repository later) are its subscribers.
 */
#[Fillable(['owner', 'name', 'url', 'note', 'state', 'failure_reason', 'claimed_at', 'closed_at'])]
class RepositoryRequest extends Model
{
    /** @use HasFactory<RepositoryRequestFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (RepositoryRequest $request): void {
            $request->token ??= Str::random(40);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => RequestState::class,
            'claimed_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * The published copy, once the request is published.
     *
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return HasMany<RequestSubscriber, $this>
     */
    public function subscribers(): HasMany
    {
        return $this->hasMany(RequestSubscriber::class);
    }

    /**
     * "owner/name".
     */
    public function fullName(): string
    {
        return "{$this->owner}/{$this->name}";
    }
}
