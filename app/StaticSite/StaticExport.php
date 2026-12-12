<?php

namespace App\StaticSite;

use App\Models\Repository;

/**
 * The static export that is running now (`php artisan static:export`), or none.
 *
 * The export asks the application for its own pages, in-process, exactly as a browser would. Two things must then
 * come out differently than on the live app, and this class is the one place that knows it:
 *
 * - file URLs: the app serves videos, posters, captions, pictures and downloads from routes with a query string
 *   ("/repositories/octocat/spoon-knife/media/video?lang=en&v=…"), which a static host cannot answer. Every resource that builds such
 *   a URL passes it through fileUrl(): normally the URL comes back unchanged; during an export it becomes the path
 *   of a real file ("/repositories/octocat/spoon-knife/files/spoon-knife-en-video.mp4") and the export remembers which application
 *   URL fills that file;
 * - what the pages show: only the repositories published to the static site, and the request form instead of the
 *   actions that need a server (HandleInertiaRequests and the home page ask isActive()).
 */
final class StaticExport
{
    private static ?self $current = null;

    /**
     * The files the exported pages point to: static path => the application URL that serves its content.
     *
     * @var array<string, string>
     */
    private array $files = [];

    /**
     * @param  list<int>  $repositoryIds  the repositories the static site publishes
     */
    private function __construct(public readonly array $repositoryIds) {}

    /**
     * Start an export: from now on file URLs are static paths.
     *
     * @param  list<int>  $repositoryIds
     */
    public static function begin(array $repositoryIds): self
    {
        return self::$current = new self($repositoryIds);
    }

    /**
     * End the export: the app builds its usual URLs again.
     */
    public static function end(): void
    {
        self::$current = null;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public static function isActive(): bool
    {
        return self::$current !== null;
    }

    /**
     * The URL of a file the application serves. Outside an export, $url itself. During an export, the path of the
     * static copy: every file of a repository goes to /repositories/{owner}/{name}/files/$fileName, so two URLs that serve the
     * same file under the same name (the video and its download) become one file. $fileName must carry the right
     * extension, because a static host chooses the Content-Type by the extension.
     */
    public static function fileUrl(string $url, string $fileName): string
    {
        if (self::$current === null) {
            return $url;
        }

        $routePath = (string) parse_url($url, PHP_URL_PATH);
        $folder = preg_match('#^/repositories/'.Repository::ROUTE_PATTERN.'#', $routePath, $match) === 1 ? $match[0].'/files' : rtrim(dirname($routePath), '/');
        $path = $folder.'/'.$fileName;

        self::$current->files[$path] ??= $url;

        return $path;
    }

    /**
     * The files registered since the last call (static path => application URL), and forget them.
     *
     * @return array<string, string>
     */
    public function takeFiles(): array
    {
        $files = $this->files;
        $this->files = [];

        return $files;
    }
}
