<?php

namespace App\Http\Controllers\Repository;

use App\Enums\ProcessingRunStatus;
use App\Http\Resources\RepositoryResource;
use App\Http\Resources\WorkspaceResource;
use App\Http\Resources\WorkspaceVersion;
use App\Incremental\RepositoryCompleteness;
use App\Models\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every page of a repository („Prezentare”, „Documentație”, „Diagrame”, „Asistent”, „Istoric”, „Video”)
 * opens inside the same workspace (WorkspaceLayout in React), which needs the same props:
 *
 * - "repository": the repository itself (RepositoryResource = the RepositoryItem type in TypeScript);
 * - "can_delete": only the user who added it sees „Șterge” (RepositoryPolicy::delete);
 * - "can_retry": any logged-in user sees „Reîncearcă” after a failure (RepositoryPolicy::retry);
 * - "can_check_updates": any logged-in user sees „Verifică actualizări” on a ready repository
 *   (RepositoryPolicy::checkUpdates);
 * - "can_regenerate": any logged-in user sees „Regenerează tot” on a ready or failed repository
 *   (RepositoryPolicy::regenerate);
 * - "completeness": which artifacts exist and which are missing (RepositoryCompleteness), for the
 *   empty states of the chapters; a closure, like "workspace", so the status poll does not build it;
 * - "last_update": the commit and the time of the newest run that ended well, for „Actualizat la
 *   commitul … · acum 5 min” in the top bar (Faza 9); null until the first one;
 * - "workspace": the chapters on the left, the „Elemente” cards on the right and the assistant's
 *   starter questions (WorkspaceResource). It is a closure, so Inertia builds it only when the page
 *   asks for it: the status poll every 2 seconds asks for "repository" and "can_retry" only.
 *
 * "last_update", "workspace" and "completeness" are Inertia once props keyed by WorkspaceVersion: the browser
 * keeps them while moving between the pages of the repository and receives them again only when the version
 * changes; the server also keeps the built workspace in the cache under the same version.
 *
 * This trait builds them in one place, so every page controller sends exactly the same shape.
 */
trait RendersRepositoryPage
{
    /**
     * The version (see WorkspaceVersion) that keys the once props of this response. It costs a query, so it is
     * read once and kept on the request (not on the controller, which Laravel reuses between requests).
     */
    protected function workspaceVersionOf(Request $request, Repository $repository): string
    {
        return $request->attributes->get('workspace_version') ?? tap(WorkspaceVersion::of($repository), fn (string $version) => $request->attributes->set('workspace_version', $version));
    }

    /**
     * Render an Inertia page of the repository with the workspace props and the page's own props.
     *
     * @param  array<string, mixed>  $props
     */
    protected function renderRepositoryPage(Request $request, Repository $repository, string $component, array $props = []): Response
    {
        $version = $this->workspaceVersionOf($request, $repository);

        return Inertia::render($component, [
            'repository' => RepositoryResource::make($repository)->resolve(),
            'can_delete' => $request->user()?->can('delete', $repository) ?? false,
            'can_retry' => $request->user()?->can('retry', $repository) ?? false,
            'can_check_updates' => $request->user()?->can('checkUpdates', $repository) ?? false,
            'can_regenerate' => $request->user()?->can('regenerate', $repository) ?? false,
            'last_update' => Inertia::once(fn () => $this->lastUpdateOf($repository))->as("last_update:{$version}"),
            // "v2": the links became "/repositories/owner/name"; a workspace cached with the numeric links is not reused.
            'workspace' => Inertia::once(fn () => Cache::remember(
                "workspace:v2:{$repository->id}:{$version}",
                now()->addHour(),
                fn () => WorkspaceResource::make($repository)->resolve(),
            ))->as("workspace:{$version}"),
            'completeness' => Inertia::once(fn () => RepositoryCompleteness::of($repository)->toArray())->as("completeness:{$version}"),
            ...$props,
        ]);
    }

    /**
     * When the repository was last brought up to date: the newest run that succeeded, or that found
     * nothing new (skipped), with the commit it reached.
     *
     * @return array{sha: string, finished_at: string, nothing_new: bool}|null
     */
    private function lastUpdateOf(Repository $repository): ?array
    {
        $run = $repository->processingRuns()
            ->whereIn('status', [ProcessingRunStatus::Succeeded, ProcessingRunStatus::Skipped])
            ->whereNotNull('to_sha')
            ->whereNotNull('finished_at')
            ->latest('id')
            ->first();

        return $run === null ? null : [
            'sha' => $run->to_sha,
            'finished_at' => $run->finished_at->toIso8601String(),
            'nothing_new' => $run->status === ProcessingRunStatus::Skipped,
        ];
    }
}
