<?php

namespace App\Sync;

use App\Models\SyncUpload;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Cuts the received stream of an upload into the files of the bundle (bundle/ next to stream.bin) and checks the
 * size and sha256 of every one against the manifest. A file that does not match makes the chunks that carry it
 * "not received" again, so the sender can send just those and complete once more.
 */
final class UploadAssembler
{
    /**
     * Returns the paths of the files that did not match (empty when all is well). On success the manifest is written to
     * bundle/manifest.json too, so BundleImporter can read the folder.
     *
     * @return list<string>
     */
    public function assemble(SyncUpload $upload): array
    {
        $disk = Storage::disk('local');
        $stream = $disk->path($upload->directory().'/stream.bin');
        $bundle = $disk->path($upload->directory().'/bundle');
        $layout = $upload->layout();

        File::deleteDirectory($bundle);
        File::ensureDirectoryExists($bundle);

        if (! is_file($stream)) {
            touch($stream);
        }

        $in = fopen($stream, 'rb');
        $mismatched = [];
        $badChunks = [];

        foreach ($upload->manifest['entries'] as $index => $entry) {
            $target = $bundle.'/'.$entry['path'];
            File::ensureDirectoryExists(dirname($target));

            $out = fopen($target, 'wb');
            fseek($in, $layout->offsetOf($index));
            $left = $entry['size'];

            while ($left > 0) {
                $piece = (string) fread($in, min(1 << 20, $left));

                if ($piece === '') {
                    break;
                }

                fwrite($out, $piece);
                $left -= strlen($piece);
            }

            fclose($out);

            if (filesize($target) !== $entry['size'] || hash_file('sha256', $target) !== $entry['sha256']) {
                $mismatched[] = $entry['path'];
                $badChunks = [...$badChunks, ...$layout->chunksCovering($index)];
            }
        }

        fclose($in);

        if ($mismatched !== []) {
            File::deleteDirectory($bundle);
            $upload->update(['received_chunks' => array_values(array_diff($upload->received_chunks, $badChunks))]);

            return $mismatched;
        }

        file_put_contents($bundle.'/manifest.json', json_encode($upload->manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return [];
    }
}
