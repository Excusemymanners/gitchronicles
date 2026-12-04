<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\StaticSite\SiteExporter;
use App\Support\Role;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Write the static copy of the site for Vercel (SiteExporter), on the owner's computer.
 *
 *     php artisan static:export               the repositories already published (only the changed ones are written)
 *     php artisan static:export owner/name    publish one more repository (or an id)
 *     php artisan static:export --all         publish every ready repository
 *     php artisan static:export --force       write every repository again
 *
 * It ends with the size of the site and its largest file (Vercel Hobby takes files up to 100 MB).
 */
#[Signature('static:export
    {repository? : The id or "owner/name" of a ready repository to publish}
    {--all : Publish every ready repository}
    {--force : Write every repository again, even unchanged}')]
#[Description('Write the static copy of the site (Vercel Build Output) to storage/app/static-site')]
class StaticExportCommand extends Command
{
    public function handle(SiteExporter $exporter): int
    {
        if (! Role::canProcess()) {
            $this->components->error('static:export runs on the owner\'s computer, not on the public server.');

            return self::FAILURE;
        }

        $add = [];

        if (filled($this->argument('repository'))) {
            $repository = $this->find((string) $this->argument('repository'));

            if ($repository === null) {
                $this->components->error('No repository '.$this->argument('repository').'.');

                return self::FAILURE;
            }

            $add[] = $repository->id;
        }

        $result = $exporter->export($add, (bool) $this->option('all'), (bool) $this->option('force'), fn (string $line) => $this->line("  {$line}"));

        $this->components->twoColumnDetail('Written', implode(', ', $result['built']) ?: 'none');
        $this->components->twoColumnDetail('Unchanged', implode(', ', $result['skipped']) ?: 'none');
        $this->components->twoColumnDetail('Site size', Number::fileSize($result['total_bytes'], 1)." in {$result['file_count']} files");

        if ($result['largest'] !== null) {
            $this->components->twoColumnDetail('Largest file', $result['largest']['path'].' ('.Number::fileSize($result['largest']['bytes'], 1).')');
        }

        $this->components->twoColumnDetail('Folder', $exporter->staticPath());

        return self::SUCCESS;
    }

    private function find(string $name): ?Repository
    {
        return ctype_digit($name)
            ? Repository::find((int) $name)
            : Repository::firstWhere('url', 'https://github.com/'.strtolower($name));
    }
}
