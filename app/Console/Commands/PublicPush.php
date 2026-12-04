<?php

namespace App\Console\Commands;

use App\Enums\RepositoryStatus;
use App\Models\Repository;
use App\Models\SyncPublication;
use App\Support\Role;
use App\Sync\BundleUploader;
use App\Sync\PublicationCoordinator;
use App\Sync\SyncFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Worker only: upload finished repositories to the public server by hand (the owner's existing ones), or the
 * one a request waits for.
 *
 *     php artisan public:push 12            (by id)
 *     php artisan public:push owner/name
 *     php artisan public:push --all         (every ready repository)
 *
 * With PUBLIC_TARGET=vercel it exports the static site with them (static:export) and deploys it (static:deploy).
 */
#[Signature('public:push
    {repository? : The id or "owner/name" of a ready repository}
    {--all : Every ready repository}')]
#[Description('Build the bundle of a repository and upload it to the public server (worker only)')]
class PublicPush extends Command
{
    public function handle(BundleUploader $uploader): int
    {
        if (! Role::isWorker()) {
            $this->components->error('public:push works only with GITCHRONICLE_ROLE=worker.');

            return self::FAILURE;
        }

        if (PublicationCoordinator::targetsVercel()) {
            // The static site: export (the given repository, or every ready one) and deploy.
            $export = $this->call('static:export', array_filter(['repository' => $this->argument('repository'), '--all' => $this->option('all')]));

            return $export === self::SUCCESS ? $this->call('static:deploy') : $export;
        }

        $repositories = $this->option('all')
            ? Repository::where('status', RepositoryStatus::Ready)->orderBy('id')->get()
            : collect([$this->find((string) $this->argument('repository'))])->filter();

        if ($repositories->isEmpty()) {
            $this->components->error('Name a ready repository (id or owner/name) or use --all.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($repositories as $repository) {
            if ($repository->status !== RepositoryStatus::Ready) {
                $this->components->warn("{$repository->owner}/{$repository->name} is not ready, skipped.");
                $failed++;

                continue;
            }

            $this->components->info("Publishing {$repository->owner}/{$repository->name}");

            try {
                $publication = SyncPublication::where('repository_id', $repository->id)->whereIn('state', ['processing', 'pushing', 'push_failed'])->first();
                $answer = $uploader->upload(
                    $repository,
                    $publication?->remote_request_id,
                    fn (string $line) => $this->line("  {$line}"),
                    $publication?->claim_token,
                );

                SyncPublication::where('repository_id', $repository->id)->whereIn('state', ['processing', 'pushing', 'push_failed'])->update(['state' => 'published', 'error' => null]);
                $this->components->info('Published: '.($answer['url'] ?? ''));
            } catch (SyncFailed $exception) {
                $this->components->error($exception->getMessage());
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function find(string $name): ?Repository
    {
        if ($name === '') {
            return null;
        }

        return ctype_digit($name)
            ? Repository::find((int) $name)
            : Repository::firstWhere('url', 'https://github.com/'.strtolower($name));
    }
}
