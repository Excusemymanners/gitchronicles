<?php

namespace App\Diagrams;

use App\Documentation\CloneFiles;
use App\Models\Repository;

/**
 * One line of a file of the clone, as evidence under a diagram ("class TaskService : ITaskService").
 * Each file is read once (through CloneFiles, with its limits) and kept while the diagram is built.
 */
final class SourceLines
{
    /**
     * The longest excerpt kept.
     */
    public const MAX_LENGTH = 160;

    private CloneFiles $files;

    /**
     * path => its lines (empty when the file cannot be read).
     *
     * @var array<string, list<string>>
     */
    private array $lines = [];

    public function __construct(Repository $repository)
    {
        $this->files = new CloneFiles($repository);
    }

    /**
     * The trimmed text of a line (1-based), or null when the file or the line is not there.
     */
    public function line(string $path, int $line): ?string
    {
        $this->lines[$path] ??= preg_split('/\R/', (string) $this->files->read($path)) ?: [];
        $text = trim($this->lines[$path][$line - 1] ?? '');

        return $text === '' ? null : mb_substr($text, 0, self::MAX_LENGTH);
    }

    /**
     * Every line of a file (an empty list when it cannot be read).
     *
     * @return list<string>
     */
    public function all(string $path): array
    {
        return $this->lines[$path] ??= preg_split('/\R/', (string) $this->files->read($path)) ?: [];
    }
}
