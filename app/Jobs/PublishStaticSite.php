<?php

namespace App\Jobs;

use App\Models\SyncPublication;
use App\StaticSite\SiteExporter;
use App\StaticSite\VercelDeployer;
use App\Support\Role;
use App\Sync\IssueOutcome;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * On the worker, with PUBLIC_TARGET=vercel: publish a repository that was processed for a request of the static site.
 * Queued by PublicationCoordinator when everything is finished: export the site with this repository (only its pages
 * are written, the others are unchanged), deploy it to Vercel, then end the request (IssueOutcome: the issue is
 * labelled "published", gets the public link and is closed; the requesters and the owner get a mail).
 * A failure leaves the publication "push_failed"; the next `public:pull` queues it again.
 */
class PublishStaticSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public int $publicationId) {}

    public function handle(SiteExporter $exporter, VercelDeployer $deployer, IssueOutcome $outcome): void
    {
        abort_unless(Role::isWorker(), 404);

        $publication = SyncPublication::with('repository')->find($this->publicationId);

        if ($publication === null || $publication->repository === null) {
            return;
        }

        $exporter->export([$publication->repository->id]);
        $deployer->deploy();
        $outcome->published((int) $publication->remote_request_id, $publication->repository);

        $publication->update(['state' => 'published', 'error' => null]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Publishing to the static site failed.', ['publication' => $this->publicationId, 'message' => $exception?->getMessage()]);

        SyncPublication::whereKey($this->publicationId)->update(['state' => 'push_failed', 'error' => mb_substr((string) $exception?->getMessage(), 0, 500)]);
    }
}
