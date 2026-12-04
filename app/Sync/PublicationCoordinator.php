<?php

namespace App\Sync;

use App\Enums\ConsultingStatus;
use App\Enums\MediaStatus;
use App\Enums\RepositoryStatus;
use App\Jobs\CollectReadmePictures;
use App\Jobs\PublishStaticSite;
use App\Jobs\PushRepositoryBundle;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Support\Role;
use App\Support\StoredMessage;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * On the worker: decides when a repository that was processed for a request of the public server may be uploaded.
 *
 * It does not poll: it is called at the moments the pipeline already has ("completion points"): when a job of App\Jobs
 * ends (FinishProcessing, the media renders, the consulting report, the README pictures: AppServiceProvider listens
 * to the queue's JobProcessed and JobFailed events) and when a repository's status becomes "failed". Each call asks
 * one question: is everything the public pages show finished? When it is, one UPDATE moves the publication from
 * "processing" to "pushing" (so only one caller wins) and PushRepositoryBundle is queued (PublishStaticSite when the public
 * copy is the static site on Vercel). When the processing failed, the request is reported as failed with the stored message.
 */
final class PublicationCoordinator
{
    public function __construct(private readonly SyncClient $client) {}

    /**
     * Called after a queued job ended: if it is one of ours and belongs to a repository, look at that repository.
     */
    public function afterJob(Job $job): void
    {
        if (! Role::isWorker() || ! str_starts_with($job->resolveName(), 'App\\Jobs\\')) {
            return;
        }

        try {
            $command = unserialize($job->payload()['data']['command'] ?? '');
        } catch (Throwable) {
            return;
        }

        $repository = is_object($command) && isset($command->repository) && $command->repository instanceof Repository ? $command->repository : null;

        if ($repository === null) {
            return;
        }

        if ($job->resolveName() === CollectReadmePictures::class) {
            Cache::put(self::picturesKey($repository), true, now()->addDays(2));
        }

        $this->check($repository->fresh() ?? $repository);
    }

    /**
     * The question: may the repository be uploaded now (or has it failed)?
     */
    public function check(Repository $repository): void
    {
        if (! Role::isWorker()) {
            return;
        }

        $publication = SyncPublication::where('repository_id', $repository->id)->where('state', 'processing')->first();

        if ($publication === null) {
            return;
        }

        if ($repository->status === RepositoryStatus::Failed) {
            $this->fail($publication, $repository);

            return;
        }

        if ($repository->status !== RepositoryStatus::Ready || ! $this->isFinished($repository)) {
            return;
        }

        $won = SyncPublication::whereKey($publication->id)->where('state', 'processing')->update(['state' => 'pushing']);

        if ($won === 1) {
            self::targetsVercel() ? PublishStaticSite::dispatch($publication->id) : PushRepositoryBundle::dispatch($publication->id);
        }
    }

    /**
     * Whether everything the public pages show exists or is definitely not coming: no video or slides still waiting
     * or rendering, no consulting report still working, and the README pictures step ended.
     */
    public function isFinished(Repository $repository): bool
    {
        if ($repository->mediaAssets()->whereIn('status', [MediaStatus::Pending, MediaStatus::Running])->exists()) {
            return false;
        }

        if ($repository->consultingReports()->whereIn('status', [ConsultingStatus::Pending, ConsultingStatus::Running])->exists()) {
            return false;
        }

        return Cache::get(self::picturesKey($repository), false) === true;
    }

    /**
     * Whether the public copy is the static site on Vercel (PUBLIC_TARGET=vercel) rather than the live server.
     */
    public static function targetsVercel(): bool
    {
        return config('gitchronicle.public_target') === 'vercel';
    }

    /**
     * The README pictures step has no row to ask: its end is remembered here (per commit), when the job ends.
     */
    private static function picturesKey(Repository $repository): string
    {
        return "publication:pictures:{$repository->id}:{$repository->last_sha}";
    }

    private function fail(SyncPublication $publication, Repository $repository): void
    {
        $message = StoredMessage::render($repository->error) ?? 'The repository could not be processed.';

        $publication->update(['state' => 'failed', 'error' => $message]);

        try {
            self::targetsVercel()
                ? app(IssueOutcome::class)->failed((int) $publication->remote_request_id, $message)
                : $this->client->reportFailed($publication->remote_request_id, $message, $publication->claim_token);
        } catch (SyncFailed $exception) {
            Log::warning('Could not report a failed request to the public server.', ['request' => $publication->remote_request_id, 'message' => $exception->getMessage()]);
        }
    }
}
