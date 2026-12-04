<?php

namespace App\StaticSite;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Deploys the exported site to Vercel with its Build Output API: `vercel deploy --prebuilt --prod` in the Vercel
 * project folder (static_site.path). The project is VERCEL_ORG_ID + VERCEL_PROJECT_ID, or the one `npx vercel link`
 * wrote to <path>/.vercel/project.json; the account is VERCEL_TOKEN, or the CLI's own login (`npx vercel login`) when
 * the token is not set, so no secret has to be typed into .env. Nothing is built on Vercel; the CLI uploads only the files Vercel does not have
 * yet (it compares their hashes), so a new repository uploads its own pages and files, not the whole site.
 *
 * Before deploying it compares the site with the files of the last deploy (deployed-files.json) and tells how much
 * changed: Vercel Hobby refuses uploads over 100 MB, so a big first deploy is better done a few repositories at a time.
 */
class VercelDeployer
{
    public const HOBBY_UPLOAD_BYTES = 100 * 1024 * 1024;

    public function isConfigured(): bool
    {
        return $this->hasProjectIds() || is_file($this->root().'/.vercel/project.json');
    }

    /**
     * The files of the site that changed since the last deploy, and their size.
     *
     * @return array{files: int, bytes: int}
     */
    public function changes(): array
    {
        $previous = $this->deployedFiles();
        $files = 0;
        $bytes = 0;

        foreach ($this->currentFiles() as $path => $file) {
            if (($previous[$path] ?? null) !== $file['hash']) {
                $files++;
                $bytes += $file['bytes'];
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Deploy to production. Returns the address of the deployment the CLI printed.
     *
     * @throws RuntimeException when the settings are missing or the CLI fails
     */
    public function deploy(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Link the Vercel project once (npx vercel link in '.$this->root().') or set VERCEL_ORG_ID and VERCEL_PROJECT_ID in .env.');
        }

        $command = ['npx', '--yes', 'vercel@latest', 'deploy', '--prebuilt', '--prod', '--yes'];
        $token = (string) config('gitchronicle.static_site.token');

        if ($token !== '') {
            $command = [...$command, '--token', $token];
        }

        $result = Process::path($this->root())
            ->env($this->hasProjectIds() ? ['VERCEL_ORG_ID' => (string) config('gitchronicle.static_site.org_id'), 'VERCEL_PROJECT_ID' => (string) config('gitchronicle.static_site.project_id')] : [])
            ->timeout(1800)
            ->run($command);

        if (! $result->successful()) {
            // The CLI never prints the token; the output says what went wrong.
            throw new RuntimeException('vercel deploy failed: '.mb_substr(trim($result->errorOutput()."\n".$result->output()), -800));
        }

        File::put($this->manifestPath(), json_encode(array_map(fn (array $file): string => $file['hash'], $this->currentFiles()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        preg_match_all('#https://[\w.-]+\.vercel\.app(?:/[\w./-]*)?#', $result->output(), $matches);

        return (string) (end($matches[0]) ?: trim($result->output()));
    }

    /**
     * Every file of the Build Output (pages, files, functions, config.json) with its hash and size.
     *
     * @return array<string, array{hash: string, bytes: int}>
     */
    private function currentFiles(): array
    {
        $output = rtrim((string) config('gitchronicle.static_site.path'), '/').'/.vercel/output';
        $files = [];

        foreach (is_dir($output) ? File::allFiles($output, true) : [] as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = ['hash' => sha1_file($file->getPathname()), 'bytes' => $file->getSize()];
        }

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function deployedFiles(): array
    {
        $file = $this->manifestPath();

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    }

    private function manifestPath(): string
    {
        return $this->root().'/deployed-files.json';
    }

    private function hasProjectIds(): bool
    {
        return filled(config('gitchronicle.static_site.org_id')) && filled(config('gitchronicle.static_site.project_id'));
    }

    private function root(): string
    {
        return rtrim((string) config('gitchronicle.static_site.path'), '/');
    }
}
