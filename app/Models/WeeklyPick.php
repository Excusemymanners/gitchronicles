<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One place of the „Top săptămânal” (see App\Weekly\WeeklyTop): what the ranking said about the repository that week.
 */
#[Fillable(['week_start', 'position', 'full_name', 'url', 'description', 'language', 'stars', 'growth', 'repository_request_id'])]
class WeeklyPick extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'week_start' => 'immutable_date',
            'position' => 'integer',
            'stars' => 'integer',
            'growth' => 'integer',
        ];
    }

    public function repositoryRequest(): BelongsTo
    {
        return $this->belongsTo(RepositoryRequest::class);
    }
}
