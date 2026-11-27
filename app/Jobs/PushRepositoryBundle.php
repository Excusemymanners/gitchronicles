<?php

namespace App\Jobs;

use App\Models\SyncPublication;
use App\Support\Role;
use App\Sync\BundleUploader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * On the worker: build the bundle of a finished repository and upload it to the public server (BundleUploader).
 * Queued by PublicationCoordinator when everything is finished. A failure (the public server is unreachable, the
 * connection broke, or the 20 minutes ran out) leaves the publication "push_failed"; the next `public:pull` queues it again, and the upload
 * continues from the chunks the server already has.
 */
class PushRepositoryBundle implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public int $publicationId) {}

    public function handle(BundleUploader $uploader): void
    {
        abort_unless(Role::isWorker(), 404);

        $publication = SyncPublication::with('repository')->find($this->publicationId);

        if ($publication === null || $publication->repository === null) {
            return;
        }

        $uploader->upload($publication->repository, $publication->remote_request_id, claimToken: $publication->claim_token);

        $publication->update(['state' => 'published', 'error' => null]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Uploading a bundle failed.', ['publication' => $this->publicationId, 'message' => $exception?->getMessage()]);

        SyncPublication::whereKey($this->publicationId)->update(['state' => 'push_failed', 'error' => mb_substr((string) $exception?->getMessage(), 0, 500)]);
    }
}
