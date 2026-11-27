<?php

namespace App\Http\Controllers\Api;

use App\Enums\RequestState;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\SyncUpload;
use App\Requests\RequestTransitions;
use App\Sync\BundleImporter;
use App\Sync\BundleRejected;
use App\Sync\StreamLayout;
use App\Sync\UploadAssembler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The upload half of the sync API. A bundle is sent as one stream cut into chunks of at most 32 MB:
 *
 *   POST uploads                  start (or resume): the manifest says which files, their sizes and sha256
 *   PUT  uploads/{u}/chunks/{n}   one chunk; a chunk already received is accepted without being stored again
 *   POST uploads/{u}/complete     check every sha256, import the repository, publish its request
 *
 * The sender asks (GET uploads/{u}) or is told which chunks arrived, so a broken connection costs only the
 * chunk that was in flight.
 */
class SyncUploadController extends Controller
{
    public function start(Request $request, RequestTransitions $transitions): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'regex:~\A[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\z~'],
            'request_id' => ['nullable', 'integer'],
            'claim_token' => ['nullable', 'string'],
            'manifest' => ['required', 'array'],
            'manifest.schema_version' => ['required', 'integer'],
            'manifest.repository.url' => ['required', 'string', 'max:255'],
            'manifest.entries' => ['required', 'array', 'max:20000'],
            'manifest.entries.*.path' => ['required', 'string', 'max:300'],
            'manifest.entries.*.size' => ['required', 'integer', 'min:0'],
            'manifest.entries.*.sha256' => ['required', 'regex:~\A[a-f0-9]{64}\z~'],
        ]);

        if (! $this->claimIsCurrent($data['request_id'] ?? null, $data['claim_token'] ?? null, $transitions)) {
            return response()->json(['message' => 'This claim is no longer current: another claim took the request over.'], 409);
        }

        // The whole manifest is kept (it also lists the tables); validate() only returned the parts that were checked.
        $manifest = (array) $request->input('manifest');

        if ($manifest['schema_version'] !== (int) config('gitchronicle.sync.schema_version')) {
            return response()->json(['message' => 'Unknown bundle schema version: '.$manifest['schema_version'].'.'], 422);
        }

        $total = 0;

        foreach ($manifest['entries'] as $entry) {
            if (! BundleImporter::isSafePath($entry['path'])) {
                return response()->json(['message' => "The path {$entry['path']} is not allowed."], 422);
            }

            $total += $entry['size'];
        }

        if ($total > (int) config('gitchronicle.sync.max_bundle_bytes')) {
            return response()->json(['message' => 'The bundle is larger than this server accepts.'], 413);
        }

        $hash = hash('sha256', json_encode($manifest));

        $upload = SyncUpload::where('manifest_hash', $hash)->where('state', 'open')->first();

        if ($upload === null) {
            // A new bundle of the same repository replaces an unfinished older one: its bytes are useless now.
            SyncUpload::where('full_name', $data['full_name'])->where('state', 'open')->get()->each(fn (SyncUpload $old) => $this->discard($old));

            $layout = new StreamLayout($manifest['entries'], (int) config('gitchronicle.sync.chunk_bytes'));

            $upload = SyncUpload::create([
                'full_name' => $data['full_name'],
                'repository_request_id' => $data['request_id'] ?? null,
                'claim_token' => $data['claim_token'] ?? null,
                'manifest_hash' => $hash,
                'manifest' => $manifest,
                'total_bytes' => $total,
                'chunk_count' => $layout->chunkCount(),
                'received_chunks' => [],
            ]);
        }

        return response()->json($this->present($upload), 201);
    }

    public function show(SyncUpload $upload): JsonResponse
    {
        return response()->json($this->present($upload));
    }

    public function chunk(Request $request, SyncUpload $upload, int $number): JsonResponse
    {
        if ($upload->state !== 'open' || $number >= $upload->chunk_count) {
            return response()->json(['message' => 'There is no such chunk to receive.'], 404);
        }

        if (in_array($number, $upload->received_chunks, true)) {
            return response()->json(['chunk' => $number, 'already_received' => true]);
        }

        $layout = $upload->layout();
        $expected = $layout->chunkLength($number);
        $body = $request->getContent(true);

        $path = Storage::disk('local')->path($upload->directory().'/stream.bin');
        @mkdir(dirname($path), 0775, true);

        $handle = fopen($path, 'c+b');
        fseek($handle, $number * (int) config('gitchronicle.sync.chunk_bytes'));
        $body = is_resource($body) ? $body : tap(fopen('php://temp', 'r+b'), fn ($stream) => fwrite($stream, $body) && rewind($stream));
        $written = (int) stream_copy_to_stream($body, $handle, $expected);
        $tooLong = $written === $expected && stream_get_contents($body, 1) !== '';
        fflush($handle);
        fclose($handle);

        if ($written !== $expected || $tooLong) {
            return response()->json(['message' => "Chunk {$number} must have exactly {$expected} bytes."], 422);
        }

        $claimed = $request->header('X-Chunk-Sha256');

        if ($claimed !== null && ! hash_equals(strtolower($claimed), $this->hashOfChunk($path, $number, $expected))) {
            return response()->json(['message' => "Chunk {$number} does not match its sha256."], 422);
        }

        DB::transaction(function () use ($upload, $number): void {
            $fresh = SyncUpload::whereKey($upload->id)->lockForUpdate()->firstOrFail();
            $fresh->received_chunks = collect($fresh->received_chunks)->push($number)->unique()->sort()->values()->all();
            $fresh->save();
        });

        return response()->json(['chunk' => $number, 'already_received' => false]);
    }

    public function complete(SyncUpload $upload, UploadAssembler $assembler, BundleImporter $importer, RequestTransitions $transitions): JsonResponse
    {
        if ($upload->state !== 'open') {
            return response()->json(['message' => 'This upload is already finished.', 'state' => $upload->state], 409);
        }

        $missing = array_values(array_diff(range(0, max(0, $upload->chunk_count - 1)), $upload->received_chunks));

        if ($upload->chunk_count > 0 && $missing !== []) {
            return response()->json(['message' => 'Some chunks are missing.', 'missing_chunks' => $missing], 409);
        }

        if (! $this->claimIsCurrent($upload->repository_request_id, $upload->claim_token, $transitions)) {
            $upload->update(['state' => 'failed', 'error' => 'The claim is no longer current.']);
            Storage::disk('local')->deleteDirectory($upload->directory());

            return response()->json(['message' => 'This claim is no longer current: another claim took the request over.'], 409);
        }

        $mismatched = $assembler->assemble($upload);

        if ($mismatched !== []) {
            return response()->json(['message' => 'Some files do not match their sha256; send the chunks again.', 'mismatched' => $mismatched, 'received' => $upload->fresh()->received_chunks], 422);
        }

        try {
            $repository = $importer->import(Storage::disk('local')->path($upload->directory().'/bundle'));
        } catch (BundleRejected $exception) {
            $upload->update(['state' => 'failed', 'error' => $exception->getMessage()]);
            Storage::disk('local')->deleteDirectory($upload->directory());

            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Log::error('Sync import failed.', ['upload' => $upload->uuid, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            $upload->update(['state' => 'failed', 'error' => 'The import failed on the server.']);

            return response()->json(['message' => 'The import failed on the server.'], 500);
        }

        $upload->update(['state' => 'imported']);
        Storage::disk('local')->deleteDirectory($upload->directory());

        $this->publishRequest($upload, $repository->url, $repository, $transitions);

        return response()->json(['repository_id' => $repository->id, 'url' => route('repositories.show', $repository)]);
    }

    /**
     * An upload made for a request (not a hand push) must carry the token of the CURRENT claim: a worker whose lease
     * was taken back and given to a newer claim cannot publish over it.
     */
    private function claimIsCurrent(?int $requestId, ?string $token, RequestTransitions $transitions): bool
    {
        if ($requestId === null) {
            return true;
        }

        $request = RepositoryRequest::find($requestId);

        return $request !== null && $transitions->holds($request, $token);
    }

    /**
     * The request this bundle answers becomes "published": the one named by the sender, or else the open request for the
     * same repository (a repository pushed by hand that somebody had asked for).
     */
    private function publishRequest(SyncUpload $upload, string $url, Repository $repository, RequestTransitions $transitions): void
    {
        $request = $upload->repository_request_id !== null
            ? RepositoryRequest::find($upload->repository_request_id)
            : RepositoryRequest::where('url', $url)->whereIn('state', [RequestState::Received->value, RequestState::Claimed->value, RequestState::Processing->value])->first();

        if ($request !== null) {
            $transitions->publish($request, $repository);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SyncUpload $upload): array
    {
        return [
            'upload' => $upload->uuid,
            'state' => $upload->state,
            'chunk_bytes' => (int) config('gitchronicle.sync.chunk_bytes'),
            'chunk_count' => $upload->chunk_count,
            'total_bytes' => (int) $upload->total_bytes,
            'received' => $upload->received_chunks,
        ];
    }

    private function discard(SyncUpload $upload): void
    {
        Storage::disk('local')->deleteDirectory($upload->directory());
        $upload->delete();
    }

    private function hashOfChunk(string $path, int $number, int $length): string
    {
        $handle = fopen($path, 'rb');
        fseek($handle, $number * (int) config('gitchronicle.sync.chunk_bytes'));
        $context = hash_init('sha256');
        $left = $length;

        while ($left > 0 && ! feof($handle)) {
            $piece = (string) fread($handle, min(1 << 20, $left));
            hash_update($context, $piece);
            $left -= strlen($piece);
        }

        fclose($handle);

        return hash_final($context);
    }
}
