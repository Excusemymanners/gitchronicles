<?php

namespace App\Sync;

use App\Models\Repository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the bundle of a repository and uploads it to the public server, chunk by chunk, sending only the chunks
 * the server does not have yet (an interrupted upload continues where it stopped, also after a restart: the same
 * bundle gives the same manifest, so the server finds its half-received upload).
 */
final class BundleUploader
{
    private const MAX_ROUNDS = 3;

    public function __construct(private readonly BundleExporter $exporter, private readonly SyncClient $client) {}

    /**
     * Upload the repository. $progress, when given, is called with a short line for each step.
     *
     * @param  (callable(string): void)|null  $progress
     * @return array<string, mixed> the server's answer (repository_id, url)
     *
     * @throws SyncFailed
     */
    public function upload(Repository $repository, ?int $requestId = null, ?callable $progress = null, ?string $claimToken = null): array
    {
        $say = $progress ?? fn (string $line) => null;
        $directory = Storage::disk('local')->path("sync/bundles/{$repository->id}");

        try {
            $say('Building the bundle…');
            $manifest = $this->exporter->export($repository, $directory);

            $upload = $this->client->startUpload($manifest, "{$repository->owner}/{$repository->name}", $requestId, $claimToken);
            $layout = new StreamLayout($manifest['entries'], $upload['chunk_bytes']);
            $received = $upload['received'];

            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $missing = array_values(array_diff(range(0, max(0, $upload['chunk_count'] - 1)), $received));
                $say(sprintf('Uploading %d of %d chunks (%d already on the server)…', count($missing), $upload['chunk_count'], count($received)));

                foreach ($missing as $number) {
                    $this->client->sendChunk($upload['upload'], $number, $layout->readChunk($directory, $number));
                }

                $answer = $this->client->complete($upload['upload']);

                if ($answer['status'] === 200) {
                    return $answer;
                }

                if (! isset($answer['received'])) {
                    throw new SyncFailed('The public server could not import the bundle: '.($answer['message'] ?? 'unknown error'));
                }

                $received = $answer['received'];
            }

            throw new SyncFailed('The bundle could not be verified by the public server after '.self::MAX_ROUNDS.' tries.');
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
