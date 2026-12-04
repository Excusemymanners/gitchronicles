<?php

namespace App\Diagrams;

use App\Analysis\ClassGraph;
use App\Analysis\ModuleGrouper;
use App\Models\CodeSymbol;
use App\Models\Repository;
use App\Models\RepositoryFile;
use Illuminate\Support\Collection;

/**
 * How a project is used, from its real files only: who uses it (an "actor"), what they can do (an "action") and
 * the code that answers each action (its "handler"), every one with the file and line it was read from.
 *
 * - web routes and pages: Laravel (routes/*.php), Express-like routers, Flask/FastAPI decorators, Django paths,
 *   ASP.NET attributes and minimal APIs, Spring mappings, Go handlers, Rails routes, React Router;
 * - commands: Artisan commands and schedules, argparse/click subcommands, JavaScript and Go command builders,
 *   a shell `case "$1" in` dispatcher, the --flags an entry file (Program.cs, main.*) reads, and the commands the
 *   README documents for the project's own program (matched to the code that handles them);
 * - screens of a desktop or mobile app: classes built on a window, form, page or view class;
 * - the setup commands of the README (install, build, run), handled by the manifest or script they run;
 * - a library without any of these: the names its entry file exports, grouped by the file that defines them.
 *
 * Nothing is guessed: an action without a handler found in the code keeps only its own evidence.
 */
final class UsageFacts
{
    /**
     * The people and programs that use a project, in the order the diagram lists them.
     */
    public const ACTORS = [
        'visitor' => 'Visitor (browser)',
        'app_user' => 'App user',
        'cli' => 'Command-line user',
        'api' => 'Another program (HTTP API)',
        'admin' => 'Administrator',
        'service' => 'Outside service (webhook)',
        'scheduler' => 'Scheduler (runs on its own)',
        'program' => 'Another program (uses the library)',
        'developer' => 'Developer (sets it up)',
    ];

    /**
     * At most this many code files are read, each at most MAX_FILE_BYTES.
     */
    public const MAX_FILES = 1500;

    public const MAX_FILE_BYTES = 400 * 1024;

    /**
     * At most this many actions of one detector (a big router has hundreds of routes; the diagram shows 15).
     */
    public const MAX_PER_SOURCE = 40;

    /**
     * Programs whose README commands set the project up rather than use it, with the file that defines what they do.
     */
    private const SETUP_TOOLS = [
        'npm' => 'package.json', 'yarn' => 'package.json', 'pnpm' => 'package.json', 'bun' => 'package.json',
        'composer' => 'composer.json', 'pip' => ['requirements.txt', 'pyproject.toml', 'setup.py'], 'pip3' => ['requirements.txt', 'pyproject.toml', 'setup.py'], 'poetry' => 'pyproject.toml',
        'uv' => 'pyproject.toml', 'cargo' => 'Cargo.toml', 'go' => 'go.mod', 'dotnet' => null, 'make' => 'Makefile',
        'docker' => 'Dockerfile', 'docker-compose' => 'docker-compose.yml', 'cmake' => 'CMakeLists.txt', 'gradle' => 'build.gradle',
        './gradlew' => 'build.gradle', 'mvn' => 'pom.xml', 'flutter' => 'pubspec.yaml', 'dart' => 'pubspec.yaml', 'bundle' => 'Gemfile',
        'swift' => 'Package.swift', 'git' => null, 'wget' => null, 'curl' => null, 'apt' => null, 'apt-get' => null, 'pkg' => null, 'brew' => null, 'php' => null, 'python' => null, 'python3' => null, 'node' => null,
    ];

    /**
     * The conventional entry file of a program.
     */
    private const ENTRY_FILE = '/(^|\/)(Program\.cs|Main\.(java|kt)|main\.(go|rs|c|cpp|py|ts|js)|cli\.(py|ts|js|rb)|__main__\.py)\z/';

    /**
     * Base classes (not in the repository) of a window, a page or a screen.
     */
    private const SCREEN_BASES = [
        'Form', 'Window', 'UserControl', 'Panel', 'Page', 'ContentPage', 'Activity', 'AppCompatActivity', 'ComponentActivity',
        'Fragment', 'StatelessWidget', 'StatefulWidget', 'UIViewController', 'View', 'QWidget', 'QMainWindow', 'QDialog',
        'JFrame', 'JPanel', 'Frame', 'Screen',
    ];

    /**
     * The files read in this run: path => lines.
     *
     * @var array<string, list<string>>
     */
    private array $lines = [];

    private ?SourceLines $source = null;

    /**
     * The repository being read.
     */
    private int $repositoryId = 0;

    /**
     * The paths of its code files.
     *
     * @var list<string>
     */
    private array $codePaths = [];

    /**
     * The class graph of the repository being read (for screens and handlers).
     *
     * @var array<string, mixed>
     */
    private array $graph = [];

    /**
     * Create the collector.
     */
    public function __construct(
        private ClassGraph $classGraph,
        private CodeOverview $overview,
    ) {}

    /**
     * Every action found, each with its actor, handler and evidence.
     *
     * @return list<array{actor: string, action: string, detail: string|null, handler: array{label: string, path: string, line: int}|null, evidence: array{path: string, line: int, excerpt: string|null}}>
     */
    public function collect(Repository $repository): array
    {
        $this->source = new SourceLines($repository);
        $this->repositoryId = $repository->id;
        $this->lines = [];
        $this->graph = $this->classGraph->build($repository);
        $files = $this->codeFiles($repository);
        $this->codePaths = $files->pluck('path')->all();
        $allPaths = $repository->files()->pluck('path')->all();

        $flags = $this->entryFlags($files);
        $commands = [...$this->artisanCommands($files), ...$this->subcommands($files), ...$this->shellDispatch($files), ...$flags];
        $routes = [
            ...$this->laravelRoutes($files), ...$this->jsRoutes($files), ...$this->pythonRoutes($files), ...$this->dotnetRoutes($files),
            ...$this->javaRoutes($files), ...$this->goRoutes($files), ...$this->railsRoutes($files), ...$this->reactRoutes($files),
        ];
        [$documented, $setup] = $this->readmeCommands($repository, $allPaths, $commands);

        // A command the README documents replaces the same command found in the code: it says how it is typed. When
        // the README documents the program's commands, the --flags read only from the code are internal ones.
        $documentedKeys = array_flip(array_filter(array_map(fn (array $action): ?string => $action['key'] ?? null, $documented)));
        $commands = array_values(array_filter($commands, fn (array $action): bool => ! isset($documentedKeys[$action['key'] ?? ''])
            && ($documented === [] || ! in_array($action, $flags, true))));

        $actions = [...$routes, ...$this->screens(), ...$documented, ...$commands, ...$this->schedules($files)];

        if ($actions === []) {
            $actions = $this->libraryApi($repository, $files, $allPaths);
        }

        return array_map(fn (array $action): array => [
            'actor' => $action['actor'],
            'action' => $action['action'],
            'detail' => $action['detail'] ?? null,
            'handler' => $action['handler'] ?? null,
            'evidence' => $action['evidence'],
        ], [...$actions, ...$setup]);
    }

    /**
     * The code files of the application (no tests, configuration or examples), or of the root folder when all
     * the code is there; at most MAX_FILES.
     *
     * @return Collection<int, RepositoryFile>
     */
    private function codeFiles(Repository $repository): Collection
    {
        [$modules] = $this->overview->applicationModules($repository);
        $moduleIds = $modules->pluck('id')->all();
        $rootId = $repository->modules()->where('path', ModuleGrouper::ROOT_MODULE)->value('id');

        return $repository->files()
            ->whereIn('language', CodeOverview::CODE_LANGUAGES)
            ->where(fn ($query) => $query->whereIn('module_id', $moduleIds)->orWhere('module_id', $rootId)->orWhere('path', 'like', 'routes/%'))
            ->where('size_bytes', '<=', self::MAX_FILE_BYTES)
            ->orderBy('path')
            ->limit(self::MAX_FILES)
            ->get(['id', 'path', 'language', 'module_id']);
    }

    /**
     * Each line of the files of the given languages that matches a pattern, as [file, line number, matches].
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @param  list<string>  $languages
     * @return list<array{RepositoryFile, int, array<int, string>}>
     */
    private function matches(Collection $files, array $languages, string $pattern, ?callable $pathFilter = null): array
    {
        $found = [];

        foreach ($files as $file) {
            if (! in_array($file->language, $languages, true) || ($pathFilter !== null && ! $pathFilter($file->path))) {
                continue;
            }

            foreach ($this->linesOf($file->path) as $index => $line) {
                if (preg_match($pattern, $line, $match) === 1) {
                    $found[] = [$file, $index + 1, $match];

                    if (count($found) >= self::MAX_PER_SOURCE * 3) {
                        return $found;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function linesOf(string $path): array
    {
        return $this->lines[$path] ??= $this->source?->all($path) ?? [];
    }

    /**
     * The evidence of an action: a line of a file.
     *
     * @return array{path: string, line: int, excerpt: string|null}
     */
    private function evidence(string $path, int $line): array
    {
        return ['path' => $path, 'line' => $line, 'excerpt' => $this->source?->line($path, $line)];
    }

    /**
     * Laravel routes: `Route::get('/x', [XController::class, 'show'])`, invokable controllers, views and Inertia pages.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function laravelRoutes(Collection $files): array
    {
        $actions = [];
        $pattern = '/Route::(get|post|put|patch|delete|any|view|inertia|resource|apiResource)\s*\(\s*[\'"]([^\'"]*)[\'"]\s*(?:,\s*(.*))?/i';

        foreach ($this->matches($files, ['PHP'], $pattern, fn (string $path): bool => str_starts_with($path, 'routes/')) as [$file, $line, $match]) {
            $verb = strtolower($match[1]);
            $uri = '/'.ltrim($match[2], '/');
            $rest = $match[3] ?? '';
            $handler = null;
            $detail = null;

            if (preg_match('/([\w\\\\]+)::class\s*,\s*[\'"](\w+)[\'"]/', $rest, $target) === 1) {
                $handler = $this->methodHandler($target[1], $target[2]);
            } elseif (preg_match('/^\s*\\\\?([\w\\\\]+)::class/', $rest, $target) === 1) {
                $handler = $this->methodHandler($target[1], in_array($verb, ['resource', 'apiresource'], true) ? null : '__invoke');
            } elseif (in_array($verb, ['view', 'inertia'], true) && preg_match('/^\s*[\'"]([^\'"]+)[\'"]/', $rest, $page) === 1) {
                $detail = "page {$page[1]}";
            }

            $method = match ($verb) {
                'view', 'inertia', 'any' => 'GET',
                'resource', 'apiresource' => 'GET, POST, PUT, DELETE',
                default => strtoupper($verb),
            };

            $actions[] = [
                'actor' => $this->webActor($file->path, $uri),
                'action' => "{$method} {$uri}",
                'detail' => $detail,
                'handler' => $handler ?? ['label' => $file->path, 'path' => $file->path, 'line' => $line],
                'evidence' => $this->evidence($file->path, $line),
            ];
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Who calls a web address: a program for an API route, an outside service for a webhook, an administrator
     * for an admin page, a visitor otherwise.
     */
    private function webActor(string $path, string $uri): string
    {
        return match (true) {
            str_contains($uri, 'webhook') => 'service',
            str_ends_with($path, 'api.php') || preg_match('#(^|/)api(/|$)#', $uri) === 1 => 'api',
            preg_match('#(^|/)admin(/|$)#', $uri) === 1 => 'admin',
            default => 'visitor',
        };
    }

    /**
     * Express, Koa, Fastify or Hono routes: `app.get('/x', handler)`, `router.post('/x', ...)`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function jsRoutes(Collection $files): array
    {
        $pattern = '/\b(?:app|router|server|api|routes?)\.(get|post|put|patch|delete|all)\(\s*[\'"`](\/[^\'"`]*)[\'"`]/';

        return $this->routeActions($this->matches($files, ['JavaScript', 'TypeScript'], $pattern), fn (array $match): array => [strtoupper($match[1]), $match[2]]);
    }

    /**
     * Flask and FastAPI decorators (the handler is the function under them) and Django `path('x/', view)`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function pythonRoutes(Collection $files): array
    {
        $actions = [];

        foreach ($this->matches($files, ['Python'], '/@\w+\.(route|get|post|put|patch|delete)\(\s*[\'"]([^\'"]+)[\'"]/') as [$file, $line, $match]) {
            $function = $this->nextDefinition($file->path, $line, '/^\s*(?:async\s+)?def\s+(\w+)/');
            $method = $match[1] === 'route' ? 'GET' : strtoupper($match[1]);
            $actions[] = $this->webAction($file, $line, $method, $match[2], $function);
        }

        foreach ($this->matches($files, ['Python'], '/\bpath\(\s*[\'"]([^\'"]*)[\'"]\s*,\s*([\w.]+)/') as [$file, $line, $match]) {
            $actions[] = $this->webAction($file, $line, 'GET', '/'.$match[1], null, $this->symbolHandler((string) last(explode('.', $match[2]))));
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * ASP.NET: `[Route("api/tasks")]` on a controller and `[HttpGet("{id}")]` on its methods; minimal APIs `app.MapGet("/x", ...)`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function dotnetRoutes(Collection $files): array
    {
        $actions = [];

        foreach ($files->where('language', 'C#') as $file) {
            $prefix = '';
            $controller = null;

            foreach ($this->linesOf($file->path) as $index => $text) {
                if (preg_match('/\[Route\(\s*"([^"]*)"\s*\)\]/', $text, $route) === 1) {
                    $prefix = $route[1];
                }
                if (preg_match('/\bclass\s+(\w+)/', $text, $class) === 1) {
                    $controller = $class[1];
                }
                if (preg_match('/\[Http(Get|Post|Put|Delete|Patch)(?:\(\s*"([^"]*)"\s*\))?\]/', $text, $attribute) === 1) {
                    $path = trim(str_replace('[controller]', strtolower(preg_replace('/Controller\z/', '', (string) $controller) ?? ''), $prefix).'/'.($attribute[2] ?? ''), '/');
                    $method = $this->nextDefinition($file->path, $index + 1, '/\b(?:public|private|protected|internal)\b[^=(]*?\b(\w+)\s*\(/');
                    $actions[] = $this->webAction($file, $index + 1, strtoupper($attribute[1]), '/'.$path, $method, $method === null || $controller === null ? null : $this->methodHandler($controller, $method[0]));
                }
                if (preg_match('/\.Map(Get|Post|Put|Delete|Patch)\(\s*"([^"]+)"/', $text, $minimal) === 1) {
                    $actions[] = $this->webAction($file, $index + 1, strtoupper($minimal[1]), $minimal[2], null);
                }
            }
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Spring: `@GetMapping("/x")` (with the class's `@RequestMapping("/api")` before it).
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function javaRoutes(Collection $files): array
    {
        $actions = [];

        foreach ($files->whereIn('language', ['Java', 'Kotlin']) as $file) {
            $prefix = '';

            foreach ($this->linesOf($file->path) as $index => $text) {
                if (preg_match('/@(Get|Post|Put|Delete|Patch|Request)Mapping\(\s*(?:(?:value|path)\s*=\s*)?"([^"]*)"/', $text, $mapping) !== 1) {
                    continue;
                }
                $next = $this->nextDefinition($file->path, $index + 1, '/\b(?:public\s+)?(?:fun\s+)?[\w<>\[\], ]*?\b(\w+)\s*\(/');

                if ($mapping[1] === 'Request' && preg_match('/\b(class|interface)\b/', implode(' ', array_slice($this->linesOf($file->path), $index, 4))) === 1) {
                    $prefix = $mapping[2];

                    continue;
                }

                $method = $mapping[1] === 'Request' ? 'GET' : strtoupper($mapping[1]);
                $actions[] = $this->webAction($file, $index + 1, $method, '/'.trim($prefix.'/'.$mapping[2], '/'), $next);
            }
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Go: `http.HandleFunc("/x", handler)`, `r.GET("/x", handler)` and the like.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function goRoutes(Collection $files): array
    {
        $pattern = '/\.(HandleFunc|Handle|GET|POST|PUT|DELETE|PATCH|Get|Post|Put|Delete|Patch)\(\s*"(\/[^"]*)"/';

        return $this->routeActions($this->matches($files, ['Go'], $pattern), fn (array $match): array => [in_array($match[1], ['HandleFunc', 'Handle'], true) ? 'GET' : strtoupper($match[1]), $match[2]]);
    }

    /**
     * Rails: config/routes.rb `get '/x', to: 'tasks#show'` and `resources :tasks`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function railsRoutes(Collection $files): array
    {
        $actions = [];
        $isRoutes = fn (string $path): bool => str_ends_with($path, 'config/routes.rb');

        foreach ($this->matches($files, ['Ruby'], '/^\s*(get|post|put|patch|delete|resources|resource)\s+[:\'"]([\w\/{}:.-]+)[\'"]?(?:.*to:\s*[\'"](\w+)#(\w+)[\'"])?/', $isRoutes) as [$file, $line, $match]) {
            $handler = isset($match[3]) ? $this->methodHandler(str_replace(' ', '', ucwords(str_replace('_', ' ', $match[3]))).'Controller', $match[4]) : null;
            $method = str_starts_with($match[1], 'resource') ? 'GET, POST, PUT, DELETE' : strtoupper($match[1]);
            $actions[] = $this->webAction($file, $line, $method, '/'.ltrim($match[2], '/'), null, $handler);
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * React Router: `<Route path="/x" element={<Page />} />`, handled by the component it shows.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function reactRoutes(Collection $files): array
    {
        $actions = [];

        foreach ($this->matches($files, ['JavaScript', 'TypeScript'], '/<Route\s[^>]*path=["\']([^"\']+)["\'][^>]*element=\{\s*<(\w+)/') as [$file, $line, $match]) {
            $actions[] = $this->webAction($file, $line, 'GET', $match[1], null, $this->symbolHandler($match[2]));
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Routes whose handler is the matched line itself (an inline function) or the function named after the path.
     *
     * @param  list<array{RepositoryFile, int, array<int, string>}>  $matches
     * @return list<array<string, mixed>>
     */
    private function routeActions(array $matches, callable $methodAndPath): array
    {
        $actions = [];

        foreach ($matches as [$file, $line, $match]) {
            [$method, $path] = $methodAndPath($match);
            $named = preg_match('/[\'"`]\s*,\s*(?:[\w.]+\.)?([A-Za-z_]\w*)\s*\)/', $this->linesOf($file->path)[$line - 1] ?? '', $name) === 1 ? $this->symbolHandler($name[1]) : null;
            $actions[] = $this->webAction($file, $line, $method, $path, null, $named);
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * One web action; the handler is the given one, the function defined right after the line, or the line itself.
     *
     * @param  array{string, int}|null  $function  [name, line] of the function under a decorator or attribute
     * @param  array{label: string, path: string, line: int}|null  $handler
     * @return array<string, mixed>
     */
    private function webAction(RepositoryFile $file, int $line, string $method, string $path, ?array $function, ?array $handler = null): array
    {
        $path = '/'.ltrim($path, '/');

        return [
            'actor' => $this->webActor($file->path, $path),
            'action' => "{$method} {$path}",
            'handler' => $handler ?? ($function !== null
                ? ['label' => $function[0], 'path' => $file->path, 'line' => $function[1]]
                : ['label' => basename($file->path), 'path' => $file->path, 'line' => $line]),
            'evidence' => $this->evidence($file->path, $line),
        ];
    }

    /**
     * The first definition after a line (within 6 lines) that matches a pattern, as [name, line].
     *
     * @return array{string, int}|null
     */
    private function nextDefinition(string $path, int $line, string $pattern): ?array
    {
        $lines = $this->linesOf($path);

        for ($index = $line; $index < min(count($lines), $line + 6); $index++) {
            if (preg_match($pattern, $lines[$index], $match) === 1) {
                return [$match[1], $index + 1];
            }
        }

        return null;
    }

    /**
     * Artisan commands (`protected $signature = 'repositories:process {id?}'`, `Artisan::command('x')`) and
     * Symfony console commands (`#[AsCommand(name: 'x')]`).
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function artisanCommands(Collection $files): array
    {
        $actions = [];
        $pattern = '/(?:\$signature\s*=\s*[\'"]|#\[Signature\(\s*[\'"]|Artisan::command\(\s*[\'"]|AsCommand\(\s*(?:name:\s*)?[\'"])([\w:.-]+)/';

        foreach ($this->matches($files, ['PHP'], $pattern) as [$file, $line, $match]) {
            $class = $this->classAt($file->path, $line);
            $handle = $class === null ? null : $this->methodHandler($class, 'handle');
            $actions[] = [
                'actor' => 'cli',
                'action' => "php artisan {$match[1]}",
                'key' => $match[1],
                'handler' => $handle ?? ['label' => $class ?? basename($file->path), 'path' => $file->path, 'line' => $line],
                'evidence' => $this->evidence($file->path, $line),
            ];
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Subcommands declared in code: argparse `add_parser('x')`, click/typer `@cli.command('x')`, commander/yargs
     * `.command('x')`, cobra `Use: "x"`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function subcommands(Collection $files): array
    {
        $found = [
            ...$this->matches($files, ['Python'], '/add_parser\(\s*[\'"]([\w-]+)[\'"]/'),
            ...$this->matches($files, ['Python'], '/@\w+\.command\(\s*(?:name\s*=\s*)?[\'"]([\w-]+)[\'"]/'),
            ...$this->matches($files, ['JavaScript', 'TypeScript'], '/\.command\(\s*[\'"]([\w-]+)/'),
            ...$this->matches($files, ['Go'], '/\bUse:\s*"([\w-]+)/'),
        ];

        return array_slice(array_map(fn (array $item): array => [
            'actor' => 'cli',
            'action' => basename($item[0]->path).' '.$item[2][1],
            'key' => $item[2][1],
            'handler' => ['label' => basename($item[0]->path), 'path' => $item[0]->path, 'line' => $item[1]],
            'evidence' => $this->evidence($item[0]->path, $item[1]),
        ], $found), 0, self::MAX_PER_SOURCE);
    }

    /**
     * A shell tool's subcommands: the top-level patterns of a `case "$1" in` (or `case $COMMAND in`) dispatcher,
     * written inside a function (`nvm install`) or a script (`./tool.sh build`).
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function shellDispatch(Collection $files): array
    {
        $best = [];

        foreach ($files->where('language', 'Shell') as $file) {
            $lines = $this->linesOf($file->path);
            $owner = basename($file->path);

            foreach ($lines as $index => $text) {
                if (preg_match('/^\s*(?:function\s+)?([\w-]+)\s*\(\)\s*\{?\s*$/', $text, $function) === 1) {
                    $owner = $function[1];
                }

                // `case "$1" in`, `case $COMMAND in`, `case "${NVM_COMMAND}" in`, ...
                if (preg_match('/^\s*case\s+"?\$\{?(1[-:]*|\w*(?:COMMAND|CMD|ACTION|command|cmd|action)\w*)\}?"?\s+in\b/', $text) !== 1) {
                    continue;
                }

                $actions = $this->casePatterns($file->path, $lines, $index, $owner);

                // The tool's dispatcher is the case with the most subcommands (a helper may have a small one).
                if (count($actions) >= 2 && count($actions) > count($best)) {
                    $best = $actions;
                }
            }
        }

        return array_slice($best, 0, self::MAX_PER_SOURCE);
    }

    /**
     * The top-level patterns of the `case` that starts at a line, as subcommands of the function (or script) that
     * contains it: `'install' | 'i')` -> "nvm install", handled at that line.
     *
     * @param  list<string>  $lines
     * @return list<array<string, mixed>>
     */
    private function casePatterns(string $path, array $lines, int $caseLine, string $owner): array
    {
        $actions = [];
        $indent = null;

        for ($next = $caseLine + 1; $next < min(count($lines), $caseLine + 4000); $next++) {
            if (preg_match('/^\s*esac\b/', $lines[$next]) === 1 && $indent !== null && strlen($lines[$next]) - strlen(ltrim($lines[$next])) < $indent) {
                break;
            }
            if (preg_match('/^(\s*)[\'"]?([a-z][\w-]*)[\'"]?\s*(?:\|\s*[\'"]?-{0,2}[\w-]+[\'"]?\s*)*\)/', $lines[$next], $pattern) !== 1) {
                continue;
            }

            $indent ??= strlen($pattern[1]);

            if (strlen($pattern[1]) === $indent) {
                $actions[] = [
                    'actor' => 'cli',
                    'action' => "{$owner} {$pattern[2]}",
                    'key' => $pattern[2],
                    'handler' => ['label' => $owner, 'path' => $path, 'line' => $next + 1],
                    'evidence' => $this->evidence($path, $next + 1),
                ];
            }
        }

        return $actions;
    }

    /**
     * The `--flags` the entry file of a program reads (Program.cs, main.*, cli.*): `args.Contains("--guard")`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function entryFlags(Collection $files): array
    {
        $actions = [];
        $entries = $files->filter(fn (RepositoryFile $file): bool => preg_match(self::ENTRY_FILE, $file->path) === 1);

        foreach ($entries as $file) {
            $seen = [];

            foreach ($this->linesOf($file->path) as $index => $text) {
                if (preg_match('/\b(args|argv|arguments|Args)\b/', $text) !== 1 || preg_match_all('/["\'](--[a-z][\w-]*)["\']/', $text, $flags) === 0) {
                    continue;
                }

                foreach ($flags[1] as $flag) {
                    if (! isset($seen[$flag])) {
                        $seen[$flag] = true;
                        $actions[] = [
                            'actor' => 'cli',
                            'action' => $flag,
                            'key' => $flag,
                            'handler' => ['label' => basename($file->path), 'path' => $file->path, 'line' => $index + 1],
                            'evidence' => $this->evidence($file->path, $index + 1),
                        ];
                    }
                }
            }
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * Scheduled work: `Schedule::command('x')->daily()`, `$schedule->job(new X)`.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @return list<array<string, mixed>>
     */
    private function schedules(Collection $files): array
    {
        $actions = [];

        foreach ($this->matches($files, ['PHP'], '/(?:Schedule::|\$schedule->)(command|job|call)\(\s*(?:new\s+)?[\'"]?([\w:\\\\.-]+)/') as [$file, $line, $match]) {
            $when = preg_match('/->(everyMinute|everyFiveMinutes|everyTenMinutes|everyFifteenMinutes|everyThirtyMinutes|hourly|daily|weekly|monthly|yearly|dailyAt|twiceDaily|cron)\b/', $this->linesOf($file->path)[$line - 1] ?? '', $frequency) === 1 ? ' ('.$frequency[1].')' : '';
            $actions[] = [
                'actor' => 'scheduler',
                'action' => 'runs '.class_basename(str_replace('::class', '', $match[2])).$when,
                'handler' => ['label' => basename($file->path), 'path' => $file->path, 'line' => $line],
                'evidence' => $this->evidence($file->path, $line),
            ];
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * The screens of a desktop or mobile app: classes built (directly or through classes of the repository) on a
     * window, form, page or view class of a UI framework. A name alone ("WrittenPage") is not enough.
     *
     * @return list<array<string, mixed>>
     */
    private function screens(): array
    {
        $parents = [];
        foreach ($this->graph['relations'] ?? [] as $relation) {
            if ($relation['kind'] === 'extends') {
                $parents[$relation['from']] = $relation['to'];
            }
        }

        $actions = [];

        foreach ($this->graph['classes'] ?? [] as $id => $class) {
            // A name starting with "_" is a private helper base, not a screen someone opens.
            if ($class['kind'] !== 'class' || str_starts_with($class['name'], '_') || ! $this->isScreen($id, $parents)) {
                continue;
            }

            $actions[] = [
                'actor' => 'app_user',
                'action' => 'opens the '.$this->words($class['name']),
                'handler' => ['label' => $class['name'], 'path' => $class['path'], 'line' => $class['start_line']],
                'evidence' => $this->evidence($class['path'], $class['start_line']),
            ];
        }

        // A base class of other screens is not a screen of its own.
        $bases = array_flip(array_map(fn (int $id): string => $this->graph['classes'][$id]['name'], array_values($parents)));

        return array_slice(array_values(array_filter($actions, fn (array $action): bool => ! isset($bases[$action['handler']['label']]))), 0, self::MAX_PER_SOURCE);
    }

    /**
     * Whether a class is a screen: built on a screen base class of a UI framework (followed through at most
     * 5 classes of the repository).
     *
     * @param  array<int, int>  $parents
     */
    private function isScreen(int $id, array $parents): bool
    {
        $classes = $this->graph['classes'];

        for ($depth = 0, $current = $id; $depth < 5 && $current !== null; $depth++, $current = $parents[$current] ?? null) {
            foreach ($this->graph['external_bases'][$current] ?? [] as $base) {
                if ($base['kind'] === 'extends' && in_array($base['name'], self::SCREEN_BASES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * "BoostPage" -> "boost page", "MainForm" -> "main form".
     */
    private function words(string $name): string
    {
        return strtolower(trim((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $name)));
    }

    /**
     * The commands of the README's code blocks: the ones of the project's own program (matched to the code that
     * handles them) and the setup commands (install, build, run), at most 3.
     *
     * @param  list<string>  $allPaths
     * @param  list<array<string, mixed>>  $commands  the commands found in the code
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function readmeCommands(Repository $repository, array $allPaths, array $commands): array
    {
        $readme = collect($allPaths)->first(fn (string $path): bool => preg_match('/\Areadme(\.md|\.markdown)?\z/i', $path) === 1);

        if ($readme === null) {
            return [[], []];
        }

        $programs = $this->programNames($repository, $allPaths, $commands);
        $byKey = collect($commands)->keyBy('key');
        $documented = [];
        $setup = [];
        $inBlock = false;

        foreach ($this->linesOf($readme) as $index => $text) {
            if (preg_match('/^\s*(```|~~~)/', $text) === 1) {
                $inBlock = ! $inBlock;

                continue;
            }

            // A prompt ("$ ", "> ") and `sudo` are not part of the command.
            $command = trim((string) preg_replace(['/^\s*(?:\$|>|PS>|#\s(?=\w))\s*/', '/^sudo\s+(?:-\S+\s+)*/'], '', $text));

            if (! $inBlock || $command === '' || preg_match('/^[\w.\/\\\\:-]+(\s|$)/', $command) !== 1) {
                continue;
            }

            $words = preg_split('/\s+/', $command) ?: [];

            // `npx hyperframes init`, `bunx tool x`: the program is the word after the runner.
            if (in_array($words[0], ['npx', 'bunx', 'pnpx'], true) && isset($words[1])) {
                $words = array_slice($words, 1);
                $command = implode(' ', $words);
            }

            $program = strtolower((string) preg_replace('/\.exe\z/i', '', basename(str_replace('\\', '/', $words[0]))));
            $argument = $words[1] ?? null;

            if (isset($programs[$program])) {
                // "TaskBoost.exe --guard    start hidden in the tray": the command, then what it does.
                [$typed, $explained] = array_pad(preg_split('/\s{2,}|\s+#\s+/', $command, 2) ?: [$command], 2, null);
                $key = $argument !== null && preg_match('/\A-{0,2}[\w:-]+\z/', $argument) === 1 && str_contains($typed, $argument) ? $argument : null;
                $handler = $key !== null ? ($byKey->get($key)['handler'] ?? $this->literalHandler($key)) : $this->entryHandler();
                // `nvm use 22` and `nvm use 20` are one action: the first example is kept.
                $documented[$program.' '.($key ?? '')] ??= [
                    'actor' => 'cli',
                    'action' => mb_strimwidth($typed, 0, 60, '…'),
                    'detail' => $explained === null ? null : mb_strimwidth($explained, 0, 80, '…'),
                    'key' => $key,
                    'handler' => $handler,
                    'evidence' => $this->evidence($readme, $index + 1),
                ];
            } elseif (array_key_exists($words[0], self::SETUP_TOOLS) && ! isset($setup[$words[0]])) {
                $setup[$words[0]] = [
                    'actor' => 'developer',
                    'action' => mb_strimwidth($command, 0, 60, '…'),
                    'handler' => $this->setupHandler($words, $allPaths),
                    'evidence' => $this->evidence($readme, $index + 1),
                ];
            } elseif (preg_match('/\A(\.\/)?[\w.-]+\.(sh|bat|cmd|ps1)\z/', $words[0]) === 1 && in_array(ltrim($words[0], './'), $allPaths, true)) {
                $script = ltrim($words[0], './');
                $setup[$script] = [
                    'actor' => 'developer',
                    'action' => mb_strimwidth($command, 0, 60, '…'),
                    'handler' => ['label' => $script, 'path' => $script, 'line' => 1],
                    'evidence' => $this->evidence($readme, $index + 1),
                ];
            }
        }

        // At most three setup commands; the ones whose file is in the repository first (`wget …/setup | bash` before `apt update`).
        $setup = array_values($setup);
        usort($setup, fn (array $a, array $b): int => ($a['handler'] === null) <=> ($b['handler'] === null));

        return [array_values($documented), array_slice($setup, 0, 3)];
    }

    /**
     * The file a setup command works with: a file of the repository named in the command (`python app.py`,
     * `node server.js`), else the tool's manifest (package.json for npm, the .csproj for dotnet), when it exists.
     *
     * @param  list<string>  $words
     * @param  list<string>  $allPaths
     * @return array{label: string, path: string, line: int}|null
     */
    private function setupHandler(array $words, array $allPaths): ?array
    {
        $paths = array_flip($allPaths);
        // A file of the repository named in the command, also as the end of a URL: `wget -qO- …/raw/master/setup | bash`.
        $named = collect(array_slice($words, 1))
            ->map(fn (string $word): string => preg_match('#\Ahttps?://#', $word) === 1 ? basename((string) parse_url($word, PHP_URL_PATH)) : ltrim($word, './'))
            ->first(fn (string $word): bool => $word !== '' && isset($paths[$word]));
        $manifests = (array) (self::SETUP_TOOLS[$words[0]] ?? []);
        $manifest = collect($manifests)->first(fn (string $candidate): bool => isset($paths[$candidate]));
        $manifest ??= $words[0] === 'dotnet' ? collect($allPaths)->first(fn (string $path): bool => preg_match('/\.(csproj|sln)\z/', $path) === 1) : null;
        $path = $named ?? $manifest;

        return $path === null ? null : ['label' => basename($path), 'path' => $path, 'line' => 1];
    }

    /**
     * The function a program starts in (Main in Program.cs, main in main.go, ...), for the command that only names
     * the program; the one in a conventional entry file when several files have one.
     *
     * @return array{label: string, path: string, line: int}|null
     */
    private function entryHandler(): ?array
    {
        $mains = CodeSymbol::query()
            ->join('repository_files', 'repository_files.id', '=', 'code_symbols.repository_file_id')
            ->where('code_symbols.repository_id', $this->repositoryId)
            ->whereIn('code_symbols.name', ['Main', 'main'])
            ->whereIn('code_symbols.kind', ['method', 'function'])
            ->limit(20)
            ->get(['code_symbols.name', 'code_symbols.start_line', 'repository_files.path']);
        $main = $mains->first(fn (CodeSymbol $symbol): bool => preg_match(self::ENTRY_FILE, (string) $symbol->getAttribute('path')) === 1)
            ?? ($mains->count() === 1 ? $mains->first() : null);

        return $main === null ? null : ['label' => $main->name, 'path' => $main->getAttribute('path'), 'line' => $main->start_line];
    }

    /**
     * The names under which the project's own program is typed: the repository's name, the `bin` entries of its
     * package.json and composer.json, its Python scripts, and the shell functions that dispatch subcommands.
     *
     * @param  list<string>  $allPaths
     * @param  list<array<string, mixed>>  $commands
     * @return array<string, true>
     */
    private function programNames(Repository $repository, array $allPaths, array $commands): array
    {
        $names = [strtolower($repository->name) => true];

        // The manifests of the root and of the packages of a monorepo (packages/cli/package.json).
        $manifests = array_filter($allPaths, fn (string $path): bool => preg_match('#\A([^/]+/){0,2}(package|composer)\.json\z#', $path) === 1 && ! str_contains($path, 'node_modules'));

        foreach (array_slice(array_values($manifests), 0, 40) as $manifest) {
            $json = json_decode(implode("\n", $this->linesOf($manifest)), true);
            $bin = is_array($json) ? ($json['bin'] ?? null) : null;
            $binNames = is_string($bin) ? [(string) ($json['name'] ?? '')] : (is_array($bin) ? array_map(fn ($value, $key): string => is_string($key) ? $key : basename((string) $value), $bin, array_keys($bin)) : []);

            foreach ($binNames as $name) {
                $names[strtolower(basename($name))] = true;
            }
        }

        if (in_array('pyproject.toml', $allPaths, true)) {
            $inScripts = false;
            foreach ($this->linesOf('pyproject.toml') as $text) {
                if (preg_match('/^\s*\[/', $text) === 1) {
                    $inScripts = preg_match('/^\s*\[(project\.scripts|tool\.poetry\.scripts)\]/', $text) === 1;
                } elseif ($inScripts && preg_match('/^\s*([\w.-]+)\s*=/', $text, $script) === 1) {
                    $names[strtolower($script[1])] = true;
                }
            }
        }

        foreach ($commands as $command) {
            if (str_contains($command['action'], ' ') && ! str_starts_with($command['action'], 'php artisan')) {
                $names[strtolower(strtok($command['action'], ' '))] = true;
            }
        }

        unset($names['']);

        return $names;
    }

    /**
     * The code line that handles a documented subcommand or flag: the first line of the application's code that
     * names it as a string ("--guard", 'install'), or null.
     *
     * @return array{label: string, path: string, line: int}|null
     */
    private function literalHandler(string $word): ?array
    {
        // A CLI often keeps one file per command: commands/init.ts handles `tool init`.
        $name = ltrim($word, '-');
        $commandFile = collect($this->codePaths)->first(fn (string $path): bool => preg_match('#(^|/)(commands?|cmds?|cli)/(.+/)?'.preg_quote($name, '#').'\.\w+\z#', $path) === 1);

        if ($commandFile !== null) {
            return ['label' => basename($commandFile), 'path' => $commandFile, 'line' => 1];
        }

        // Otherwise the first line that names it as a string, looking in the command-line code first.
        $read = $this->lines;
        uksort($read, fn (string $a, string $b): int => (preg_match('#(^|/)(cli|bin|commands?|cmd)(/|\.)|(^|/)(Program\.cs|main\.\w+)\z#', $b) === 1) <=> (preg_match('#(^|/)(cli|bin|commands?|cmd)(/|\.)|(^|/)(Program\.cs|main\.\w+)\z#', $a) === 1));

        foreach ($read as $path => $lines) {
            if (preg_match('/\.(md|markdown|json|toml|ya?ml|txt)\z/i', $path) === 1) {
                continue;
            }

            foreach ($lines as $index => $text) {
                if (str_contains($text, "\"{$word}\"") || str_contains($text, "'{$word}'")) {
                    return ['label' => basename($path), 'path' => $path, 'line' => $index + 1];
                }
            }
        }

        return null;
    }

    /**
     * A library's public API: the names its entry file exports (package.json main/exports, a Python package's
     * __init__.py, a Rust lib.rs), each handled by the file that defines it. Without such an entry: its most used
     * classes.
     *
     * @param  Collection<int, RepositoryFile>  $files
     * @param  list<string>  $allPaths
     * @return list<array<string, mixed>>
     */
    private function libraryApi(Repository $repository, Collection $files, array $allPaths): array
    {
        $entry = $this->libraryEntry($allPaths);
        $actions = [];

        if ($entry !== null) {
            foreach ($this->linesOf($entry) as $index => $text) {
                $names = match (true) {
                    preg_match('/^\s*export\s+(?:default\s+)?(?:async\s+)?(?:function\*?|class|const|let)\s+(\w+)/', $text, $match) === 1 => [$match[1]],
                    preg_match('/^\s*export\s*\{([^}]*)\}/', $text, $match) === 1 => array_map(fn (string $name): string => trim((string) preg_replace('/^.*\bas\s+/', '', $name)), explode(',', $match[1])),
                    preg_match('/^\s*from\s+\.[\w.]*\s+import\s+\(?([\w ,]+)/', $text, $match) === 1 => array_map('trim', explode(',', $match[1])),
                    preg_match('/^\s*pub\s+(?:fn|struct|enum|trait|mod)\s+(\w+)/', $text, $match) === 1 => [$match[1]],
                    default => [],
                };

                foreach (array_filter($names, fn (string $name): bool => preg_match('/\A[A-Za-z_]\w*\z/', $name) === 1 && $name !== 'default') as $name) {
                    $handler = $this->symbolHandler($name) ?? ['label' => $name, 'path' => $entry, 'line' => $index + 1];
                    $actions[] = [
                        'actor' => 'program',
                        'action' => preg_match('/\A\p{Lu}/u', $name) === 1 ? "uses {$name}" : "calls {$name}()",
                        'detail' => $handler['path'],
                        'handler' => $handler,
                        'evidence' => $this->evidence($entry, $index + 1),
                    ];
                }
            }
        }

        if ($actions === []) {
            $usedBy = [];
            foreach ($this->graph['relations'] ?? [] as $relation) {
                $usedBy[$relation['to']] = ($usedBy[$relation['to']] ?? 0) + 1;
            }
            arsort($usedBy);
            $codeFileIds = $files->pluck('id')->flip();

            foreach (array_keys($usedBy) as $id) {
                $class = $this->graph['classes'][$id];
                if (isset($codeFileIds[$class['file_id']]) && in_array($class['kind'], ['class', 'interface', 'trait', 'struct'], true)) {
                    $actions[] = [
                        'actor' => 'program',
                        'action' => "uses {$class['name']}",
                        'detail' => $class['path'],
                        'handler' => ['label' => $class['name'], 'path' => $class['path'], 'line' => $class['start_line']],
                        'evidence' => $this->evidence($class['path'], $class['start_line']),
                    ];
                }
            }
        }

        return array_slice($actions, 0, self::MAX_PER_SOURCE);
    }

    /**
     * The file a library is entered by: package.json's exports/module/main (the TypeScript source when the
     * entry is a built file), the shortest Python package __init__.py, or src/lib.rs.
     *
     * @param  list<string>  $allPaths
     */
    private function libraryEntry(array $allPaths): ?string
    {
        $paths = array_flip($allPaths);

        if (isset($paths['package.json'])) {
            $json = json_decode(implode("\n", $this->linesOf('package.json')), true);
            $exports = is_array($json) ? ($json['exports'] ?? null) : null;
            $candidates = array_filter([
                is_string($exports) ? $exports : null,
                is_array($exports) && is_string($exports['.'] ?? null) ? $exports['.'] : null,
                is_array($json) && is_string($json['module'] ?? null) ? $json['module'] : null,
                is_array($json) && is_string($json['main'] ?? null) ? $json['main'] : null,
            ]);

            foreach ($candidates as $candidate) {
                $path = ltrim($candidate, './');
                $source = preg_replace(['#^(dist|lib|build)/#', '/\.(c|m)?js\z/'], ['src/', '.ts'], $path);

                foreach ([$path, $source, preg_replace('/\.ts\z/', '.js', (string) $source), 'src/index.ts', 'index.js'] as $option) {
                    if (is_string($option) && isset($paths[$option])) {
                        return $option;
                    }
                }
            }
        }

        $init = collect($allPaths)
            ->filter(fn (string $path): bool => str_ends_with($path, '/__init__.py') && ! str_contains($path, 'test'))
            ->sortBy(fn (string $path): int => substr_count($path, '/'))
            ->first();

        return $init ?? (isset($paths['src/lib.rs']) ? 'src/lib.rs' : null);
    }

    /**
     * The class that contains a line of a file (its innermost class), or null.
     */
    private function classAt(string $path, int $line): ?string
    {
        $inside = array_filter($this->graph['classes'] ?? [], fn (array $class): bool => $class['path'] === $path && $class['start_line'] <= $line && $class['end_line'] >= $line);
        usort($inside, fn (array $a, array $b): int => ($a['end_line'] - $a['start_line']) <=> ($b['end_line'] - $b['start_line']));

        return $inside[0]['name'] ?? null;
    }

    /**
     * A class of the repository (by its name, or the last part of a namespaced name), and one of its methods
     * when it is given and found: "TasksController.Create" at the method's line.
     *
     * @return array{label: string, path: string, line: int}|null
     */
    private function methodHandler(string $className, ?string $method): ?array
    {
        // App\Http\Controllers\DiagramsController -> DiagramsController, looked for under http/controllers.
        $parts = preg_split('/[\\\\\/]/', trim($className, '\\')) ?: [$className];
        $name = (string) array_pop($parts);
        $folder = strtolower(implode('/', array_slice($parts, 1)));
        $candidates = array_values(array_filter($this->graph['classes'] ?? [], fn (array $class): bool => $class['name'] === $name));

        if (count($candidates) > 1 && $folder !== '') {
            $candidates = array_values(array_filter($candidates, fn (array $class): bool => str_contains(strtolower($class['path']), strtolower($folder)))) ?: $candidates;
        }

        if (count($candidates) !== 1) {
            return null;
        }

        $class = $candidates[0];
        $symbol = $method === null ? null : CodeSymbol::query()
            ->where('repository_file_id', $class['file_id'])
            ->where('kind', 'method')
            ->where('name', $method)
            ->whereBetween('start_line', [$class['start_line'], $class['end_line']])
            ->first(['start_line']);

        return $symbol === null
            ? ['label' => $name, 'path' => $class['path'], 'line' => $class['start_line']]
            : ['label' => "{$name}.{$method}", 'path' => $class['path'], 'line' => $symbol->start_line];
    }

    /**
     * A function or class of the repository with this name, when exactly one file defines it.
     *
     * @param  list<string>  $kinds
     * @return array{label: string, path: string, line: int}|null
     */
    private function symbolHandler(string $name, array $kinds = [...ClassGraph::CLASS_KINDS, 'function']): ?array
    {
        $symbols = CodeSymbol::query()
            ->join('repository_files', 'repository_files.id', '=', 'code_symbols.repository_file_id')
            ->where('code_symbols.name', $name)
            ->whereIn('code_symbols.kind', $kinds)
            ->where('code_symbols.repository_id', $this->repositoryId)
            ->limit(3)
            ->get(['code_symbols.start_line', 'repository_files.path']);

        return $symbols->pluck('path')->unique()->count() === 1
            ? ['label' => $name, 'path' => $symbols[0]->getAttribute('path'), 'line' => $symbols[0]->start_line]
            : null;
    }
}
