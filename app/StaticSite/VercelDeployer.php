<?php

namespace App\StaticSite;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Deploys the exported site to Vercel with its Build Output API: `vercel deploy --prebuilt --prod` in the Vercel
 * project folder (static_site.path), with the token and the project of this computer's .env (VERCEL_TOKEN,
 * VERCEL_ORG_ID, VERCEL_PROJECT_ID). Nothing is built on Vercel; the CLI uploads only the files Vercel does not have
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
        return filled(config('gitchronicle.static_site.token')) && filled(config('gitchronicle.static_site.org_id')) && filled(config('gitchronicle.static_site.project_id'));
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
            throw new RuntimeException('VERCEL_TOKEN, VERCEL_ORG_ID and VERCEL_PROJECT_ID must be set in .env.');
        }

        $result = Process::path((string) config('gitchronicle.static_site.path'))
            ->env(['VERCEL_ORG_ID' => (string) config('gitchronicle.static_site.org_id'), 'VERCEL_PROJECT_ID' => (string) config('gitchronicle.static_site.project_id')])
            ->timeout(1800)
            ->run(['npx', '--yes', 'vercel@latest', 'deploy', '--prebuilt', '--prod', '--yes', '--token', (string) config('gitchronicle.static_site.token')]);

        if (! $result->successful()) {
            // The CLI never prints the token; the output says what went wrong.
            throw new RuntimeException('vercel deploy failed: '.mb_substr(trim($result->errorOutput()."\n".$result->output()), -800));
        }

        File::put($this->manifestPath(), json_encode(array_map(fn (array $file): string => $file['hash'], $this->currentFiles()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        preg_match_all('#https://\S+\.vercel\.app\S*#', $result->output(), $matches);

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
        return rtrim((string) config('gitchronicle.static_site.path'), '/').'/deployed-files.json';
    }
}
