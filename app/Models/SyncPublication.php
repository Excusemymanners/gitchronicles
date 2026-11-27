<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * On the worker: a request of the public server that this computer claimed, and the local repository processed
 * for it. State: processing (the pipeline, the media and the report are still running), pushing (the bundle is being
 * uploaded), push_failed (the upload failed; public:pull tries it again), published, failed (the processing failed).
 */
class SyncPublication extends Model
{
    protected $guarded = [];

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
