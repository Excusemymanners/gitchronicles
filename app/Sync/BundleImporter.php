<?php

namespace App\Sync;

use App\Models\Repository;
use App\Models\User;
use App\Search\CodeSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Puts a repository bundle (BundleExporter) into this database and disk, replacing the previous copy of the same
 * repository.
 *
 * - the manifest and the sha256 of every file are checked first; a bundle of another schema version is refused;
 * - everything in the database happens in ONE transaction: the old rows of the repository are deleted and the new
 *   ones inserted with NEW ids; every column that points to another row is rewritten to the new ids, and the
 *   repository belongs to this server's owner account (the first administrator);
 * - the media files are moved into place only AFTER the transaction committed, so a failed import never
 *   leaves the old copy without its files; then the search index of the code is rebuilt (FTS).
 *
 * The repository keeps its id when it is replaced, so the links people were given keep working.
 */
final class BundleImporter
{
    private const INSERT_CHUNK = 400;

    /**
     * @throws BundleRejected when the bundle cannot be imported
     */
    public function import(string $directory): Repository
    {
        $manifest = $this->readManifest($directory);

        $this->verifyFiles($directory, $manifest);

        $oldId = (int) ($manifest['source']['repository_id'] ?? 0);
        $repositoryId = 0;

        DB::transaction(function () use ($directory, $manifest, $oldId, &$repositoryId): void {
            $repositoryId = $this->replaceRows($directory, $manifest, $oldId);
        });

        $repository = Repository::findOrFail($repositoryId);

        $this->placeFiles($directory, $repository);

        app(CodeSearch::class)->rebuild($repository);

        return $repository;
    }

    /**
     * @return array<string, mixed>
     */
    public function readManifest(string $directory): array
    {
        $path = $directory.'/manifest.json';
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($manifest)) {
            throw new BundleRejected('The bundle has no readable manifest.');
        }

        if (($manifest['schema_version'] ?? null) !== (int) config('gitchronicle.sync.schema_version')) {
            throw new BundleRejected('Unknown bundle schema version: '.json_encode($manifest['schema_version'] ?? null).'.');
        }

        foreach (BundleSchema::tables() as $table) {
            if (! isset($manifest['tables'][$table])) {
                throw new BundleRejected("The bundle has no table {$table}.");
            }
        }

        return $manifest;
    }

    /**
     * Every file named by the manifest must exist with the size and sha256 it declares.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function verifyFiles(string $directory, array $manifest): void
    {
        foreach ($manifest['entries'] ?? [] as $entry) {
            $path = $directory.'/'.$entry['path'];

            if (! self::isSafePath($entry['path']) || ! is_file($path) || filesize($path) !== $entry['size'] || hash_file('sha256', $path) !== $entry['sha256']) {
                throw new BundleRejected("The file {$entry['path']} does not match the manifest.");
            }
        }
    }

    /**
     * A relative path made of plain segments: no "..", no leading slash, no odd characters.
     */
    public static function isSafePath(string $path): bool
    {
        return preg_match('~\A(?!/)(?!.*(?:\A|/)\.\.?(?:/|\z))[A-Za-z0-9._@+ -]+(?:/[A-Za-z0-9._@+ -]+)*\z~', $path) === 1;
    }

    /**
     * The database part of the import. Returns the id of the repository.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function replaceRows(string $directory, array $manifest, int $oldId): int
    {
        $url = (string) $manifest['repository']['url'];
        $existing = DB::table('repositories')->where('url', $url)->value('id');

        if ($existing !== null) {
            $this->deleteChildren((int) $existing);
        }

        /** @var array<string, array<int, int>> $ids old id => new id, per table */
        $ids = [];
        $owner = User::where('is_admin', true)->orderBy('id')->value('id');
        $repositoryId = null;

        foreach (BundleSchema::tables() as $table) {
            $definition = BundleSchema::TABLES[$table];
            $columns = Schema::getColumnListing($table);
            $needsIds = $this->isReferenced($table);
            $buffer = [];

            foreach ($this->rows($directory.'/tables/'.$table.'.jsonl.gz') as $row) {
                $unknown = array_diff(array_keys($row), $columns);

                if ($unknown !== []) {
                    throw new BundleRejected("Table {$table} has columns this server does not know: ".implode(', ', $unknown).'.');
                }

                $oldRowId = $row['id'] ?? null;
                unset($row['id']);

                if ($table === 'repositories') {
                    $row = $this->repositoryRow($row, $owner);

                    if ($existing !== null) {
                        DB::table('repositories')->where('id', $existing)->update($row);
                        $repositoryId = (int) $existing;
                    } else {
                        $repositoryId = (int) DB::table('repositories')->insertGetId($row);
                    }

                    $ids['repositories'][(int) $oldRowId] = $repositoryId;

                    continue;
                }

                if (BundleSchema::hasRepositoryColumn($table)) {
                    $row['repository_id'] = $repositoryId;
                }

                foreach ($definition['parents'] ?? [] as $column => $parent) {
                    if (($row[$column] ?? null) !== null) {
                        $row[$column] = $ids[$parent][(int) $row[$column]] ?? null;
                    }
                }

                foreach ($definition['rewrite'] ?? [] as $column) {
                    if (is_string($row[$column] ?? null)) {
                        $row[$column] = $this->followNewId($row[$column], $oldId, $repositoryId);
                    }
                }

                if ($table === 'media_assets') {
                    $row = $this->followMediaPaths($row, $oldId, $repositoryId);
                }

                if ($needsIds) {
                    $ids[$table][(int) $oldRowId] = (int) DB::table($table)->insertGetId($row);

                    continue;
                }

                $buffer[] = $row;

                if (count($buffer) >= self::INSERT_CHUNK) {
                    DB::table($table)->insert($buffer);
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                DB::table($table)->insert($buffer);
            }

            if ($table === 'repositories' && $repositoryId === null) {
                throw new BundleRejected('The bundle has no repository row.');
            }
        }

        return $repositoryId;
    }

    /**
     * Whether another table of the bundle points at this one, so its new ids must be remembered.
     */
    private function isReferenced(string $table): bool
    {
        foreach (BundleSchema::TABLES as $definition) {
            if (in_array($table, $definition['parents'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The repositories row as this server stores it: owned by the server's owner account, ready, no error.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function repositoryRow(array $row, mixed $owner): array
    {
        $row['user_id'] = $owner;
        $row['status'] = 'ready';
        $row['error'] = null;

        return $row;
    }

    /**
     * Delete what the previous copy of the repository left (but not the repository row, which is kept).
     */
    private function deleteChildren(int $repositoryId): void
    {
        foreach (array_reverse(BundleSchema::tables()) as $table) {
            $scope = BundleSchema::TABLES[$table]['scope'];

            if ($scope === 'self') {
                continue;
            }

            if ($scope === 'repository') {
                DB::table($table)->where('repository_id', $repositoryId)->delete();

                continue;
            }

            [, $column, $parent] = explode(':', $scope);
            DB::table($table)->whereIn($column, DB::table($parent)->where('repository_id', $repositoryId)->select('id'))->delete();
        }
    }

    /**
     * The links of the form /repositories/{old id}/… in a text become /repositories/{new id}/….
     */
    private function followNewId(string $text, int $oldId, int $newId): string
    {
        if ($oldId === $newId || $oldId === 0) {
            return $text;
        }

        return preg_replace('~/repositories/'.$oldId.'(?=[/?#)"\'\s\\\\]|\z)~', '/repositories/'.$newId, $text) ?? $text;
    }

    /**
     * The paths of a media row name the media folder of the repository (media/{id}/…): they follow the new id.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function followMediaPaths(array $row, int $oldId, int $newId): array
    {
        $from = "media/{$oldId}/";
        $to = "media/{$newId}/";

        if (is_string($row['path'] ?? null) && str_starts_with($row['path'], $from)) {
            $row['path'] = $to.substr($row['path'], strlen($from));
        }

        if (is_string($row['meta'] ?? null)) {
            $row['meta'] = str_replace('"'.str_replace('/', '\\/', $from), '"'.str_replace('/', '\\/', $to), str_replace('"'.$from, '"'.$to, $row['meta']));
        }

        return $row;
    }

    /**
     * The rows of a gzip'd JSON lines file, one at a time.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(string $path): \Generator
    {
        $handle = gzopen($path, 'rb');

        if ($handle === false) {
            throw new BundleRejected('Cannot read '.basename($path).'.');
        }

        while (($line = gzgets($handle)) !== false) {
            if (trim($line) !== '') {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }

        gzclose($handle);
    }

    /**
     * Move the media files of the bundle to media/{id}: first into a neighbouring folder, then the old folder is
     * swapped for it, so there is never a moment with half of the files.
     */
    private function placeFiles(string $directory, Repository $repository): void
    {
        $disk = Storage::disk('local');
        $final = $repository->mediaDirectory();
        $incoming = $final.'.incoming';
        $old = $final.'.old';

        $disk->deleteDirectory($incoming);
        $disk->deleteDirectory($old);

        if (! is_dir($directory.'/files')) {
            $disk->deleteDirectory($final);

            return;
        }

        File::ensureDirectoryExists(dirname($disk->path($incoming)));

        if (! File::copyDirectory($directory.'/files', $disk->path($incoming))) {
            throw new RuntimeException('Could not copy the media files into place.');
        }

        if ($disk->exists($final)) {
            $disk->move($final, $old);
        }

        $disk->move($incoming, $final);
        $disk->deleteDirectory($old);
    }
}
