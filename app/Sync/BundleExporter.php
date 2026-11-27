<?php

namespace App\Sync;

use App\Models\MediaAsset;
use App\Models\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Writes everything the read-only pages need for ONE repository into a folder, the repository bundle:
 *
 *   manifest.json            schema version, the repository, the tables and every file with its size and sha256
 *   tables/{table}.jsonl.gz  one JSON object per row, gzip'd (the tables of BundleSchema::TABLES)
 *   files/…                  the media folder: videos, posters, captions, slides and the README's pictures
 *
 * The rows are exported as they are in the database (ids included): the importer gives them new ids on the
 * other side. File contents of the repository (the clone) are never part of a bundle, and neither are
 * the work folders of the video renderer.
 */
final class BundleExporter
{
    /**
     * Export the repository into $directory (emptied first) and return the manifest that was written.
     *
     * @return array<string, mixed>
     */
    public function export(Repository $repository, string $directory): array
    {
        File::deleteDirectory($directory);
        File::ensureDirectoryExists($directory.'/tables');

        $tables = [];

        foreach (BundleSchema::tables() as $table) {
            $tables[$table] = ['rows' => $this->writeTable($repository, $table, "{$directory}/tables/{$table}.jsonl.gz")];
        }

        $this->copyFiles($repository, $directory.'/files');

        $manifest = [
            'schema_version' => (int) config('gitchronicle.sync.schema_version'),
            'created_at' => now()->toIso8601String(),
            'repository' => ['full_name' => "{$repository->owner}/{$repository->name}", 'url' => $repository->url, 'last_sha' => $repository->last_sha],
            'source' => ['repository_id' => $repository->id],
            'tables' => $tables,
            'entries' => $this->entries($directory),
        ];

        file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $manifest;
    }

    /**
     * Write the rows of one table as gzip'd JSON lines and return how many there were.
     */
    private function writeTable(Repository $repository, string $table, string $path): int
    {
        $handle = gzopen($path, 'wb6');
        $rows = 0;

        foreach ($this->query($repository, $table)->orderBy("{$table}.id")->cursor() as $row) {
            gzwrite($handle, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n");
            $rows++;
        }

        gzclose($handle);

        return $rows;
    }

    /**
     * The rows of $table that belong to the repository.
     */
    private function query(Repository $repository, string $table): Builder
    {
        $scope = BundleSchema::TABLES[$table]['scope'];

        if ($scope === 'self') {
            return DB::table($table)->where("{$table}.id", $repository->id)->select("{$table}.*");
        }

        if ($scope === 'repository') {
            return DB::table($table)->where("{$table}.repository_id", $repository->id)->select("{$table}.*");
        }

        [, $column, $parent] = explode(':', $scope);

        return DB::table($table)
            ->whereIn("{$table}.{$column}", DB::table($parent)->where('repository_id', $repository->id)->select('id'))
            ->select("{$table}.*");
    }

    /**
     * Copy the files the pages serve into $target, keeping their path inside the media folder.
     * Only files that exist are copied; a missing file is simply not there (the page shows its empty state).
     */
    private function copyFiles(Repository $repository, string $target): void
    {
        $disk = Storage::disk('local');
        $prefix = $repository->mediaDirectory().'/';
        $paths = [];

        foreach ($repository->mediaAssets()->get() as $asset) {
            /** @var MediaAsset $asset */
            foreach (array_filter([$asset->path, ...array_values($asset->meta['files'] ?? [])]) as $path) {
                $paths[$path] = true;
            }
        }

        if ($repository->last_sha !== null) {
            foreach ($disk->files($prefix.'readme/'.$repository->last_sha) as $path) {
                $paths[$path] = true;
            }
        }

        foreach (array_keys($paths) as $path) {
            if (! str_starts_with($path, $prefix) || str_contains($path, '..') || ! $disk->exists($path)) {
                continue;
            }

            $destination = $target.'/'.substr($path, strlen($prefix));
            File::ensureDirectoryExists(dirname($destination));

            if (! copy($disk->path($path), $destination)) {
                throw new RuntimeException("Could not copy {$path} into the bundle.");
            }
        }
    }

    /**
     * Every file of the bundle except the manifest, in a fixed order, with its size and sha256.
     *
     * @return list<array{path: string, size: int, sha256: string}>
     */
    private function entries(string $directory): array
    {
        $entries = [];

        foreach (File::allFiles($directory, hidden: true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if ($relative === 'manifest.json') {
                continue;
            }

            $entries[] = ['path' => $relative, 'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getPathname())];
        }

        usort($entries, fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        return $entries;
    }
}
