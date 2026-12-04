<?php

namespace App\Console\Commands;

use App\Models\SyncPublication;
use App\StaticSite\SiteExporter;
use App\StaticSite\VercelDeployer;
use App\Support\Role;
use App\Sync\GitHubIssues;
use App\Sync\PublicationCoordinator;
use App\Sync\SyncClient;
use App\Sync\SyncFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Worker only: what the public server has published, what waits there, and what this computer is doing for it.
 */
#[Signature('public:status')]
#[Description('Show what the public server has and what is waiting (worker only)')]
class PublicStatus extends Command
{
    public function handle(SyncClient $client): int
    {
        if (! Role::isWorker()) {
            $this->components->error('public:status works only with GITCHRONICLE_ROLE=worker.');

            return self::FAILURE;
        }

        try {
            if (PublicationCoordinator::targetsVercel()) {
                $published = $this->staticSiteRepositories();
                $waiting = $this->waitingIssues();
            } else {
                $published = $client->repositories();
                $waiting = $client->requests('received');
            }
        } catch (SyncFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('<fg=white;options=bold>Published on the public server</>', (string) count($published));

        foreach ($published as $repository) {
            $this->components->twoColumnDetail($repository['full_name'], substr((string) $repository['last_sha'], 0, 7));
        }

        $this->components->twoColumnDetail('<fg=white;options=bold>Waiting for this computer</>', (string) count($waiting));

        foreach ($waiting as $request) {
            $this->components->twoColumnDetail($request['full_name'], 'received '.$request['created_at']);
        }

        $mine = SyncPublication::with('repository')->latest('id')->limit(20)->get();
        $this->components->twoColumnDetail('<fg=white;options=bold>Taken by this computer</>', (string) $mine->count());

        foreach ($mine as $publication) {
            $this->components->twoColumnDetail(
                $publication->repository ? "{$publication->repository->owner}/{$publication->repository->name}" : "request {$publication->remote_request_id}",
                $publication->state.($publication->error ? ': '.$publication->error : ''),
            );
        }

        return self::SUCCESS;
    }

    /**
     * PUBLIC_TARGET=vercel: what the static site publishes (the last export), and where.
     *
     * @return list<array{full_name: string, last_sha: string}>
     */
    private function staticSiteRepositories(): array
    {
        $site = config('gitchronicle.static_site.site_url');
        $this->components->twoColumnDetail('<fg=white;options=bold>Static site</>', filled($site) ? (string) $site : 'VERCEL_SITE_URL is not set');

        $deployer = app(VercelDeployer::class);
        $changes = $deployer->changes();
        $this->components->twoColumnDetail('Not deployed yet', "{$changes['files']} file(s), ".Number::fileSize($changes['bytes'], 1));

        $state = app(SiteExporter::class)->readState();

        return array_values(array_map(fn (array $repository): array => ['full_name' => (string) $repository['full_name'], 'last_sha' => ''], $state['repositories'] ?? []));
    }

    /**
     * PUBLIC_TARGET=vercel: the requests waiting in the requests repository (open issues labelled "received").
     *
     * @return list<array{full_name: string, created_at: string}>
     */
    private function waitingIssues(): array
    {
        $issues = app(GitHubIssues::class);

        if (! $issues->isConfigured()) {
            throw new SyncFailed('GITHUB_REQUESTS_REPO and GITHUB_REQUESTS_TOKEN must be set in .env.');
        }

        return array_map(fn (array $issue): array => ['full_name' => (string) $issue['title'], 'created_at' => (string) $issue['created_at']], $issues->inState('received'));
    }
}
