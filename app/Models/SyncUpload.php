<?php

namespace App\Models;

use App\Sync\StreamLayout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An upload of a repository bundle to the public server (the sync API). It keeps the manifest, which chunks
 * arrived and where the bytes are: storage/app/private/sync/uploads/{uuid}/stream.bin while it receives,
 * and bundle/ while it is checked and imported. Created by SyncUploadController; found by its uuid.
 */
class SyncUpload extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (SyncUpload $upload): void {
            $upload->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['manifest' => 'array', 'received_chunks' => 'array'];
    }

    /**
     * The folder of this upload on the "local" disk.
     */
    public function directory(): string
    {
        return "sync/uploads/{$this->uuid}";
    }

    /**
     * The chunk arithmetic of this upload's manifest.
     */
    public function layout(): StreamLayout
    {
        return new StreamLayout($this->manifest['entries'], (int) config('gitchronicle.sync.chunk_bytes'));
    }
}
