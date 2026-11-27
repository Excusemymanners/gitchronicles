<?php

namespace App\Sync;

use App\Actions\AddRepository;
use App\Actions\ReprocessRepository;
use App\Enums\RepositoryStatus;
use App\Jobs\PushRepositoryBundle;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What `php artisan public:pull` does, once: take the waiting requests of the public server, start their processing
 * with the normal pipeline (the repository belongs to the local administrator), tell the server it is processing, and
 * queue again the uploads that failed earlier. The upload of a repository itself starts later, when everything is
 * finished (PublicationCoordinator).
 */
final class PullRequests
{
    public function __construct(
        private readonly SyncClient $client,
        private readonly AddRepository $addRepository,
        private readonly ReprocessRepository $reprocess,
        private readonly PublicationCoordinator $coordinator,
    ) {}

    /**
     * @return array{claimed: int, retried: int}
     *
     * @throws SyncFailed when the public server cannot be asked
     */
    public function run(): array
    {
        $this->keepLeases();

        $claimed = 0;

        foreach ($this->client->requests('received') as $request) {
            $token = $this->client->claim($request['id']);

            if ($token === null) {
                continue;
            }

            $claimed++;
            $this->start($request, $token);
        }

        return ['claimed' => $claimed, 'retried' => $this->retryUploads()];
    }

    /**
     * A claimed request: add the repository (or take the one this computer already has), remember the request and
     * report "processing". A problem here is reported to the public server as a failure of that request.
     *
     * @param  array<string, mixed>  $request
     */
    private function start(array $request, string $token): void
    {
        try {
            $owner = User::where('is_admin', true)->orderBy('id')->first() ?? User::orderBy('id')->first();

            if ($owner === null) {
                throw new SyncFailed('This computer has no account to own the repository: create one and run users:admin.');
            }

            $existing = Repository::firstWhere('url', $request['url']);
            $repository = $existing ?? $this->addRepository->handle($owner, $request['url']);

            if ($existing !== null && $existing->status === RepositoryStatus::Failed) {
                $this->reprocess->handle($existing);
            }

            SyncPublication::updateOrCreate(['remote_request_id' => $request['id']], ['repository_id' => $repository->id, 'state' => 'processing', 'error' => null, 'claim_token' => $token]);
            $this->client->reportProcessing($request['id'], $token);

            if ($existing !== null && $existing->status === RepositoryStatus::Ready) {
                // Nothing will run for it: its README pictures step ended long ago, so do not wait for it.
                Cache::put("publication:pictures:{$repository->id}:{$repository->last_sha}", true, now()->addDays(2));
            }

            $this->coordinator->check($repository->fresh());
        } catch (Throwable $exception) {
            Log::warning('A claimed request could not be started.', ['request' => $request['id'], 'message' => $exception->getMessage()]);
            SyncPublication::updateOrCreate(['remote_request_id' => $request['id']], ['state' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 500), 'claim_token' => $token]);
            $this->client->reportFailed($request['id'], $exception instanceof SyncFailed ? $exception->getMessage() : 'The repository could not be added.', $token);
        }
    }

    /**
     * The claims are leases. Every run asks the public server which requests this computer still holds
     * (claimed or processing) and, for each:
     * - the local publication has the same claim and its repository still exists: renew the lease (heartbeat) and look
     *   at the repository again (it may have finished while the computer was off: this is how work resumes after a restart);
     * - otherwise (nothing here for it, or another claim): give it back explicitly, so it is not left waiting for the timeout.
     * A local publication whose claim the server no longer holds is marked "abandoned": its upload would be refused.
     */
    private function keepLeases(): void
    {
        $held = [];

        foreach (['claimed', 'processing'] as $state) {
            foreach ($this->client->requests($state) as $request) {
                $held[$request['id']] = $request['claim_token'] ?? null;
            }
        }

        foreach ($held as $requestId => $token) {
            $publication = SyncPublication::with('repository')->where('remote_request_id', $requestId)->first();
            $mine = $publication !== null && $token !== null && $publication->claim_token === $token
                && $publication->repository !== null && in_array($publication->state, ['processing', 'pushing', 'push_failed'], true);

            if (! $mine) {
                if ($token !== null) {
                    $this->client->release($requestId, $token);
                }

                continue;
            }

            if (! $this->client->heartbeat($requestId, $token)) {
                $publication->update(['state' => 'abandoned', 'error' => 'The claim was taken over.']);

                continue;
            }

            $this->coordinator->check($publication->repository);
        }

        SyncPublication::whereIn('state', ['processing', 'pushing', 'push_failed'])
            ->whereNotIn('remote_request_id', array_keys($held))
            ->update(['state' => 'abandoned', 'error' => 'The public server no longer holds this claim.']);
    }

    /**
     * Uploads that failed (or stopped with the computer) are queued again: the upload resumes where it stopped.
     */
    private function retryUploads(): int
    {
        $retried = 0;

        foreach (SyncPublication::where('state', 'push_failed')->orWhere(fn ($query) => $query->where('state', 'pushing')->where('updated_at', '<', now()->subMinutes(30)))->get() as $publication) {
            $publication->update(['state' => 'pushing']);
            PushRepositoryBundle::dispatch($publication->id);
            $retried++;
        }

        return $retried;
    }
}
