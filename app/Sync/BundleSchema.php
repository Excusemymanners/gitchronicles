<?php

namespace App\Sync;

/**
 * What a repository bundle holds: the tables the read-only pages need, the order they are written and read
 * in (parents before children), and for each table how to find its rows and which columns point to which table.
 *
 * - "scope": "repository" (the table has a repository_id column), "self" (the repositories row itself) or
 *   "via:{column}:{parent table}" (no repository_id of its own: the rows of the parent table's rows);
 * - "parents": the columns that hold the id of a row of another table of the bundle. The importer gives every
 *   imported row a new id and rewrites these columns to the new ids (repository_id always points to the
 *   repository itself, so it is not listed);
 * - "rewrite": text columns that contain links like /repositories/{id}/docs, which must follow the new id.
 *
 * EXCLUDED lists the tables a bundle deliberately leaves out, with the reason. A test fails when the database
 * has a table that is in neither list, so a new table cannot silently be missing from the public server.
 *
 * The files of a bundle are the repository's media folder: the videos, posters, captions and slides named by
 * the media_assets rows, and the pictures collected from the README (media/{id}/readme/{sha}).
 */
final class BundleSchema
{
    /**
     * The tables, in the order they are exported and imported.
     *
     * @var array<string, array{scope: string, parents?: array<string, string>, rewrite?: list<string>}>
     */
    public const TABLES = [
        'repositories' => ['scope' => 'self'],
        'processing_runs' => ['scope' => 'repository'],
        'modules' => ['scope' => 'repository'],
        'repository_files' => ['scope' => 'repository', 'parents' => ['module_id' => 'modules']],
        'code_symbols' => ['scope' => 'repository', 'parents' => ['repository_file_id' => 'repository_files']],
        'file_imports' => ['scope' => 'repository', 'parents' => ['repository_file_id' => 'repository_files', 'target_file_id' => 'repository_files']],
        'module_dependencies' => ['scope' => 'repository', 'parents' => ['from_module_id' => 'modules', 'to_module_id' => 'modules']],
        'code_links' => ['scope' => 'repository', 'parents' => ['repository_file_id' => 'repository_files', 'target_file_id' => 'repository_files']],
        'class_relations' => ['scope' => 'repository', 'parents' => ['repository_file_id' => 'repository_files']],
        'commits' => ['scope' => 'repository'],
        'commit_files' => ['scope' => 'via:commit_id:commits', 'parents' => ['commit_id' => 'commits']],
        'documents' => ['scope' => 'repository', 'parents' => ['module_id' => 'modules'], 'rewrite' => ['markdown']],
        'document_versions' => ['scope' => 'via:document_id:documents', 'parents' => ['document_id' => 'documents', 'processing_run_id' => 'processing_runs'], 'rewrite' => ['markdown']],
        'diagrams' => ['scope' => 'repository', 'rewrite' => ['mermaid', 'meta']],
        'diagram_versions' => ['scope' => 'repository', 'parents' => ['processing_run_id' => 'processing_runs'], 'rewrite' => ['mermaid', 'meta']],
        'code_chunks' => ['scope' => 'repository', 'parents' => ['repository_file_id' => 'repository_files']],
        'media_assets' => ['scope' => 'repository'],
        'consulting_reports' => ['scope' => 'repository', 'rewrite' => ['summary']],
        'consulting_findings' => ['scope' => 'via:consulting_report_id:consulting_reports', 'parents' => ['consulting_report_id' => 'consulting_reports']],
    ];

    /**
     * The tables no bundle carries, each with its reason.
     *
     * @var array<string, string>
     */
    public const EXCLUDED = [
        'migrations' => 'framework bookkeeping',
        'users' => 'accounts belong to each server; imported rows are attributed to the server\'s owner account',
        'password_reset_tokens' => 'accounts',
        'sessions' => 'visitors of one server',
        'cache' => 'cache of one server',
        'cache_locks' => 'cache of one server',
        'jobs' => 'queue of one server',
        'job_batches' => 'queue of one server',
        'failed_jobs' => 'queue of one server',
        'watched_repositories' => 'the Discover ranking is not about one repository',
        'star_snapshots' => 'the Discover ranking is not about one repository',
        'weekly_picks' => 'the weekly top is picked on the public server, not about one repository',
        'repository_requests' => 'requests live on the public server only',
        'request_subscribers' => 'requests live on the public server only',
        'sync_uploads' => 'bookkeeping of the public server',
        'sync_publications' => 'bookkeeping of the worker',
        'code_chunks_fts' => 'rebuilt on import by CodeSearch::rebuild()',
    ];

    /**
     * Whether a table of the bundle has a repository_id column that points at the repository.
     */
    public static function hasRepositoryColumn(string $table): bool
    {
        return (self::TABLES[$table]['scope'] ?? null) === 'repository';
    }

    /**
     * The tables, parents first.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        return array_keys(self::TABLES);
    }
}
