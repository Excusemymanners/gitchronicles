<?php

namespace App\Diagrams;

use App\Analysis\EvidencePhase;
use App\Documentation\CloneFiles;
use App\Enums\TechnologyRole;
use App\Models\Repository;
use Illuminate\Support\Str;

/**
 * Finds the parts of a repository that run (or are deployed) on their own, beyond the web projects that
 * TechnologyDetector recognizes, from what each ecosystem declares in its files:
 *
 * - Rust: a crate with a binary (src/main.rs, src/bin/, [[bin]]) is an application; a crate built as a
 *   library for other languages (crate-type cdylib/staticlib) counts only when another part loads it;
 * - Flutter: a pubspec.yaml that depends on the Flutter SDK is a "Flutter app" (with its platforms), and its
 *   android/ and ios/ folders are the shells that host it;
 * - Android (build.gradle with com.android.application) and iOS (an .xcodeproj) apps of their own;
 * - Tauri (a crate that depends on tauri) is a desktop app that shows the web interface next to it;
 * - Go: every main package (cmd/<name>/main.go, or main.go) is an application;
 * - docker-compose: every service is a container (its build folder or its image), a database, cache or
 *   broker image is a store, and depends_on, the hosts named in the environment and shared networks connect them.
 *
 * The arrows come from evidence too: a Dart DynamicLibrary.open() or flutter_rust_bridge on both sides
 * ("Calls through FFI"), a Kotlin/Java System.loadLibrary() ("Calls through JNI"), a shell hosting its app.
 * Every part keeps the manifest that proves it.
 */
final class ContainerDetector
{
    /**
     * A manifest deeper than this many folders belongs to a dependency or a sample, not to a part.
     */
    private const MAX_DEPTH = 3;

    /**
     * At most this many source files are read for FFI and JNI calls.
     */
    private const MAX_SCANNED_FILES = 400;

    /**
     * Folders whose manifests are never parts (beside the tests, examples and docs TechnologyDetector skips).
     */
    private const SKIPPED_FOLDERS = ['benches', 'fuzz', 'vendor', 'third_party', 'third-party', 'node_modules'];

    /**
     * The platforms a Flutter app can be built for, by folder.
     */
    private const FLUTTER_PLATFORMS = ['android' => 'Android', 'ios' => 'iOS', 'linux' => 'Linux', 'macos' => 'macOS', 'windows' => 'Windows', 'web' => 'web'];

    /**
     * The language of a compose build folder, by the manifest found in it.
     */
    private const BUILD_LANGUAGES = [
        'package.json' => 'nodejs', 'requirements.txt' => 'python', 'pyproject.toml' => 'python', 'go.mod' => 'go',
        'Cargo.toml' => 'rust', 'composer.json' => 'php', 'pom.xml' => 'java', 'build.gradle' => 'java',
    ];

    /**
     * The files of the clone.
     */
    private CloneFiles $clone;

    /**
     * Create the detector.
     */
    public function __construct(private TechnologyDetector $technologies) {}

    /**
     * The parts (id => part) and the arrows between them.
     *
     * @return array{parts: array<string, array{title: string, technology: Technology|null, details: list<string>, folder: string, people: bool, manifest: string}>, edges: list<array{string, string, string}>}
     */
    public function detect(Repository $repository): array
    {
        $this->clone = new CloneFiles($repository);
        $paths = array_values(array_filter(
            $repository->files()->orderBy('path')->pluck('path')->all(),
            fn (string $path): bool => ! $this->technologies->isSkipped($path) && array_intersect(explode('/', strtolower($path)), self::SKIPPED_FOLDERS) === [],
        ));

        $parts = [];
        $edges = [];
        $crates = $this->rustCrates($paths);

        foreach ($crates as $id => $crate) {
            if ($crate['binaries'] !== []) {
                $parts[$id] = $this->part($crate['tauri'] ? "{$crate['name']} · desktop app" : $crate['name'], 'rust', $crate['manifest'], $crate['folder'], array_values(array_filter([
                    $crate['tauri'] ? 'Rust · Tauri' : 'Rust',
                    'Programs: '.implode(', ', array_slice($crate['binaries'], 0, 4)),
                ])), people: $crate['tauri']);
            }
        }

        array_push($edges, ...$this->flutterApps($paths, $crates, $parts));
        array_push($edges, ...$this->nativeApps($paths, $crates, $parts));
        $this->goPrograms($paths, $parts);
        array_push($edges, ...$this->tauriInterfaces($paths, $crates, $parts));

        return ['parts' => $parts, 'edges' => $edges];
    }

    /**
     * Whether Python code in a folder is started as a program: a [project.scripts] or Poetry scripts table,
     * a manage.py or __main__.py, a web application object (FastAPI, Flask, Starlette, aiohttp, Django's
     * ASGI/WSGI application), or a file that runs when called directly (`if __name__ == "__main__":`).
     */
    public function hasPythonEntryPoint(Repository $repository, string $folder): bool
    {
        $clone = new CloneFiles($repository);
        $prefix = $folder === '' ? '' : "{$folder}/";
        $pyproject = $clone->read("{$prefix}pyproject.toml") ?? '';

        if (preg_match('/^\[(project|tool\.poetry)\.scripts\]/m', $pyproject) === 1) {
            return true;
        }

        $files = $repository->files()->where('path', 'like', "{$prefix}%.py")->orderBy('path')->limit(self::MAX_SCANNED_FILES)->pluck('path')
            ->filter(fn (string $path): bool => substr_count(substr($path, strlen($prefix)), '/') <= 2 && ! $this->technologies->isSkipped($path) && ! EvidencePhase::isBuildAndRelease($path));

        foreach ($files as $path) {
            if (in_array(basename($path), ['manage.py', '__main__.py', 'asgi.py', 'wsgi.py'], true)
                || preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:|=\s*(FastAPI|Flask|Starlette|Quart|Sanic)\s*\(|\bweb\.Application\s*\(|get_(asgi|wsgi)_application\s*\(/m', $clone->read($path) ?? '') === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The services of the compose files: every service a container (or a store, for a database, cache or broker
     * image), with the arrows depends_on, the hosts named in the environment and shared networks give. The
     * service names are returned with them, so a service built from a folder that is already drawn is that box.
     *
     * @param  list<string>  $paths
     * @return array{services: array<string, array{title: string, technology: Technology|null, details: list<string>, folder: string|null, store: bool, manifest: string}>, edges: list<array{string, string, string}>}
     */
    public function composeServices(Repository $repository, array $paths = []): array
    {
        $this->clone = new CloneFiles($repository);
        $paths = $paths !== [] ? $paths : $repository->files()->orderBy('path')->pluck('path')->all();
        $services = [];
        $edges = [];

        foreach ($paths as $path) {
            if (substr_count($path, '/') > 1 || preg_match('/\A(docker-)?compose(\.[\w-]+)?\.ya?ml\z/', basename($path)) !== 1 || str_contains(basename($path), 'override') || str_contains(basename($path), '.dev') || str_contains(basename($path), 'test')) {
                continue;
            }

            $tree = ComposeFile::parse($this->clone->read($path) ?? '');
            $base = dirname($path) === '.' ? '' : dirname($path);

            foreach (is_array($tree['services'] ?? null) ? $tree['services'] : [] as $name => $service) {
                $name = (string) $name;

                if (! is_array($service)) {
                    continue;
                }

                // A service defined in several compose files is read from the one that builds it from a folder.
                $read = $this->composeService($name, $service, $base, $path, $paths);

                if (isset($services[$name]) && ($services[$name]['folder'] !== null || $read['folder'] === null)) {
                    continue;
                }

                $services[$name] = $read;
                $services[$name]['depends_on'] = array_map('strval', array_is_list($service['depends_on'] ?? []) ? ($service['depends_on'] ?? []) : array_keys($service['depends_on']));
                $services[$name]['networks'] = array_map('strval', array_is_list($service['networks'] ?? []) ? ($service['networks'] ?? []) : array_keys($service['networks']));
                $services[$name]['environment'] = $this->environmentValues($service['environment'] ?? []);
            }
        }

        foreach ($services as $name => $service) {
            $targets = [];

            foreach ($service['depends_on'] as $other) {
                if (isset($services[$other]) && $other !== $name) {
                    $targets[$other] = $services[$other]['store'] ? 'Reads and writes' : 'Depends on';
                }
            }

            foreach ($service['environment'] as $value) {
                foreach (array_keys($services) as $other) {
                    if ($other !== $name && ! isset($targets[$other]) && preg_match('/(\A|[\/@=,\s])'.preg_quote((string) $other, '/').'(\z|[:\/,\s])/', $value) === 1) {
                        $targets[$other] = $services[$other]['store'] ? 'Reads and writes' : 'Calls · HTTP';
                    }
                }
            }

            // Without any other sign, a service on the same network as a store is taken to use it.
            if ($targets === [] && $service['networks'] !== [] && ! $service['store']) {
                foreach ($services as $other => $candidate) {
                    if ($candidate['store'] && array_intersect($service['networks'], $candidate['networks']) !== []) {
                        $targets[$other] = 'Same network';
                    }
                }
            }

            foreach ($targets as $other => $label) {
                $edges[] = [(string) $name, (string) $other, $label];
            }
        }

        return ['services' => $services, 'edges' => $edges];
    }

    /**
     * The crates of the repository (id => crate): name, folder, binaries, library name and kind, and whether
     * it uses flutter_rust_bridge or tauri.
     *
     * @param  list<string>  $paths
     * @return array<string, array{name: string, folder: string, manifest: string, binaries: list<string>, library: string|null, foreign: bool, bridge: bool, tauri: bool}>
     */
    private function rustCrates(array $paths): array
    {
        $crates = [];

        foreach ($paths as $path) {
            if (basename($path) !== 'Cargo.toml' || substr_count($path, '/') > self::MAX_DEPTH) {
                continue;
            }

            $toml = $this->clone->read($path) ?? '';

            if (preg_match('/^\[package\][^\[]*?^name\s*=\s*"([^"]+)"/ms', $toml, $name) !== 1) {
                continue;
            }

            $folder = dirname($path) === '.' ? '' : dirname($path);
            $prefix = $folder === '' ? '' : "{$folder}/";
            preg_match_all('/^\[\[bin\]\][^\[]*?^name\s*=\s*"([^"]+)"/ms', $toml, $declared);
            $binaries = $declared[1];

            if (in_array("{$prefix}src/main.rs", $paths, true)) {
                array_unshift($binaries, $name[1]);
            }

            foreach ($paths as $other) {
                if (preg_match('#\A'.preg_quote($prefix, '#').'src/bin/([\w-]+)(\.rs|/main\.rs)\z#', $other, $bin) === 1) {
                    $binaries[] = $bin[1];
                }
            }

            preg_match('/^\[lib\]([^\[]*)/ms', $toml, $lib);
            $library = preg_match('/^\s*name\s*=\s*"([^"]+)"/m', $lib[1] ?? '', $libName) === 1 ? $libName[1] : $name[1];

            $crates['rs_'.self::idPart($name[1])] = [
                'name' => $name[1],
                'folder' => $folder,
                'manifest' => $path,
                'binaries' => array_values(array_unique($binaries)),
                'library' => $library,
                'foreign' => preg_match('/crate-type\s*=\s*\[[^\]]*"(cdylib|staticlib)"/', $lib[1] ?? '') === 1,
                'bridge' => preg_match('/^\s*flutter_rust_bridge\s*=/m', $toml) === 1,
                'tauri' => preg_match('/^\s*tauri\s*=/m', $toml) === 1,
            ];
        }

        return $crates;
    }

    /**
     * The Flutter apps, the shells of their platforms (android/, ios/) and what they call: the Rust library
     * opened with DynamicLibrary.open() or shared through flutter_rust_bridge, and the one loaded by the
     * Android shell's System.loadLibrary().
     *
     * @param  list<string>  $paths
     * @param  array<string, array<string, mixed>>  $crates
     * @param  array<string, array<string, mixed>>  $parts
     * @return list<array{string, string, string}>
     */
    private function flutterApps(array $paths, array $crates, array &$parts): array
    {
        $edges = [];

        foreach ($paths as $path) {
            if (basename($path) !== 'pubspec.yaml' || substr_count($path, '/') > self::MAX_DEPTH) {
                continue;
            }

            $pubspec = $this->clone->read($path) ?? '';

            if (preg_match('/^\s+sdk:\s*flutter\s*$/m', $pubspec) !== 1) {
                continue;
            }

            $folder = dirname($path) === '.' ? '' : dirname($path);
            $prefix = $folder === '' ? '' : "{$folder}/";
            $id = 'flutter_'.self::idPart($folder === '' ? 'app' : $folder);
            $platforms = array_values(array_filter(self::FLUTTER_PLATFORMS, fn (string $label, string $platform): bool => $this->hasFolder($paths, "{$prefix}{$platform}/"), ARRAY_FILTER_USE_BOTH));
            $parts[$id] = $this->part('Flutter app', 'flutter', $path, $folder, array_values(array_filter([
                'Dart · Flutter',
                $platforms === [] ? null : 'For '.implode(', ', $platforms),
            ])), people: true);

            foreach ($this->loadedLibraries($paths, $prefix.'lib/', '.dart', '/\bDynamicLibrary\.open\s*\(\s*[\'"]([^\'"]+)[\'"]/') as $library) {
                if (($crate = $this->crateNamed($crates, $library)) !== null) {
                    $edges[] = [$id, $this->libraryPart($crate, $crates, $parts, 'the Flutter app'), 'Calls through FFI'];
                }
            }

            if (preg_match('/^\s*flutter_rust_bridge\s*:/m', $pubspec) === 1) {
                foreach ($crates as $crateId => $crate) {
                    if ($crate['bridge']) {
                        $edges[] = [$id, $this->libraryPart($crateId, $crates, $parts, 'the Flutter app'), 'Calls through FFI'];
                    }
                }
            }

            foreach (['android' => 'Android', 'ios' => 'iOS'] as $platform => $label) {
                $shell = $this->nativeShell($paths, "{$prefix}{$platform}/", $platform);

                if ($shell !== null) {
                    $shellId = "{$id}_{$platform}";
                    $parts[$shellId] = $this->part("{$label} app", $platform, $shell, "{$prefix}{$platform}", ["{$label} shell of the Flutter app"]);
                    $edges[] = [$shellId, $id, 'Hosts'];

                    foreach ($this->jniLibraries($paths, "{$prefix}{$platform}/") as $library) {
                        if (($crate = $this->crateNamed($crates, $library)) !== null) {
                            $edges[] = [$shellId, $this->libraryPart($crate, $crates, $parts, "the {$label} app"), 'Calls through JNI'];
                        }
                    }
                }
            }
        }

        return $edges;
    }

    /**
     * Android and iOS apps that are not the shell of a Flutter app.
     *
     * @param  list<string>  $paths
     * @param  array<string, array<string, mixed>>  $crates
     * @param  array<string, array<string, mixed>>  $parts
     * @return list<array{string, string, string}>
     */
    private function nativeApps(array $paths, array $crates, array &$parts): array
    {
        $edges = [];
        $shellFolders = array_column(array_filter($parts, fn (array $part): bool => in_array($part['technology']?->key, ['android', 'ios'], true)), 'folder');
        $seen = [];

        foreach ($paths as $path) {
            $platform = match (true) {
                preg_match('/\Abuild\.gradle(\.kts)?\z/', basename($path)) === 1 => 'android',
                $this->isIosProject($path) => 'ios',
                default => null,
            };

            if ($platform === null || substr_count($path, '/') > self::MAX_DEPTH + 1) {
                continue;
            }

            $folder = $platform === 'ios' ? dirname($path, 2) : dirname($path);
            $folder = $folder === '.' ? '' : $folder;
            $folder = $platform === 'android' && basename($folder) === 'app' ? (dirname($folder) === '.' ? '' : dirname($folder)) : $folder;

            if (isset($seen[$folder]) || array_filter($shellFolders, fn (string $shell): bool => $folder === $shell || str_starts_with($folder, "{$shell}/")) !== []) {
                continue;
            }

            if ($platform === 'android' && preg_match('/com\.android\.application/', $this->clone->read($path) ?? '') !== 1) {
                continue;
            }

            $seen[$folder] = true;
            $label = $platform === 'android' ? 'Android' : 'iOS';
            $id = "{$platform}_".self::idPart($folder === '' ? 'app' : $folder);
            $parts[$id] = $this->part("{$label} app", $platform, $path, $folder, [$platform === 'android' ? 'Android · Gradle' : 'iOS · Xcode'], people: true);

            foreach ($this->jniLibraries($paths, $folder === '' ? '' : "{$folder}/") as $library) {
                if (($crate = $this->crateNamed($crates, $library)) !== null) {
                    $edges[] = [$id, $this->libraryPart($crate, $crates, $parts, "the {$label} app"), 'Calls through JNI'];
                }
            }
        }

        return $edges;
    }

    /**
     * The Go programs: every main package in cmd/<name>/, or a main.go next to go.mod.
     *
     * @param  list<string>  $paths
     * @param  array<string, array<string, mixed>>  $parts
     */
    private function goPrograms(array $paths, array &$parts): void
    {
        foreach ($paths as $path) {
            $isCommand = preg_match('#(\A|/)cmd/([\w.-]+)/main\.go\z#', $path, $command) === 1;
            $isRoot = basename($path) === 'main.go' && in_array((dirname($path) === '.' ? '' : dirname($path).'/').'go.mod', $paths, true);

            if ((! $isCommand && ! $isRoot) || substr_count($path, '/') > self::MAX_DEPTH || preg_match('/^package\s+main\b/m', $this->clone->read($path) ?? '') !== 1) {
                continue;
            }

            $folder = dirname($path) === '.' ? '' : dirname($path);
            $name = $isCommand ? $command[2] : ($folder === '' ? 'Go program' : basename($folder));
            $parts['go_'.self::idPart($folder === '' ? 'main' : $folder)] = $this->part($name, 'go', $path, $folder, ['Go · main package'], people: true);
        }
    }

    /**
     * A Tauri app shows the web interface of the folder above its src-tauri/ folder.
     *
     * @param  list<string>  $paths
     * @param  array<string, array<string, mixed>>  $crates
     * @param  array<string, array<string, mixed>>  $parts
     * @return list<array{string, string, string}>
     */
    private function tauriInterfaces(array $paths, array $crates, array &$parts): array
    {
        $edges = [];

        foreach ($crates as $id => $crate) {
            if (! $crate['tauri'] || ! isset($parts[$id]) || basename($crate['folder']) !== 'src-tauri') {
                continue;
            }

            $folder = dirname($crate['folder']) === '.' ? '' : dirname($crate['folder']);
            $package = ($folder === '' ? '' : "{$folder}/").'package.json';

            if (in_array($package, $paths, true)) {
                $interface = 'ui_'.self::idPart($folder === '' ? 'tauri' : $folder);
                $parts[$interface] = $this->part('Web interface', 'javascript', $package, $folder, ['Pages in the Tauri window']);
                $edges[] = [$id, $interface, 'Shows'];
            }
        }

        return $edges;
    }

    /**
     * One compose service: a store (database, cache or broker image), or a container built from a folder of
     * the repository (its language from the manifest there) or run from an image.
     *
     * @param  array<string, mixed>  $service
     * @param  list<string>  $paths
     * @return array{title: string, technology: Technology|null, details: list<string>, folder: string|null, store: bool, manifest: string}
     */
    private function composeService(string $name, array $service, string $base, string $source, array $paths): array
    {
        $image = is_string($service['image'] ?? null) ? $service['image'] : null;
        $imageName = $image === null ? null : Str::of($image)->before('@')->afterLast('/')->before(':')->lower()->toString();
        $key = $imageName === null ? null : (TechnologyCatalog::DOCKER_IMAGES[$imageName] ?? null);
        $technology = $key === null ? null : TechnologyCatalog::make($key, $source);
        $build = $service['build'] ?? null;
        $context = is_string($build) ? $build : (is_array($build) && is_string($build['context'] ?? null) ? $build['context'] : null);

        if ($context !== null) {
            $folder = trim(preg_replace('#(\A|/)\./#', '$1', ltrim(($base === '' ? '' : "{$base}/").$context, './')) ?? '', '/');

            foreach (self::BUILD_LANGUAGES as $manifest => $language) {
                if (in_array(($folder === '' ? '' : "{$folder}/").$manifest, $paths, true)) {
                    $technology = TechnologyCatalog::make($language, $source);

                    break;
                }
            }

            if ($technology === null && array_filter($paths, fn (string $path): bool => str_starts_with($path, $folder === '' ? '' : "{$folder}/") && str_ends_with($path, '.csproj')) !== []) {
                $technology = TechnologyCatalog::make('dotnet', $source);
            }

            return ['title' => $name, 'technology' => $technology, 'details' => array_values(array_filter([$technology?->name, 'Built from '.($folder === '' ? 'the root folder' : "{$folder}/")])), 'folder' => $folder, 'store' => false, 'manifest' => $source];
        }

        $store = in_array($technology?->role, [TechnologyRole::Database, TechnologyRole::Cache], true);

        return ['title' => $name, 'technology' => $technology, 'details' => array_values(array_filter([$image === null ? null : "Image {$image}"])), 'folder' => null, 'store' => $store, 'manifest' => $source];
    }

    /**
     * The values of a compose "environment" (a list of KEY=value, or a map).
     *
     * @return list<string>
     */
    private function environmentValues(mixed $environment): array
    {
        if (! is_array($environment)) {
            return [];
        }

        $values = [];

        // Only plain values can name a host or a URL; nested lists or maps (and empty values) are skipped.
        foreach ($environment as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $values[] = is_int($key) ? Str::after($text, '=') : $text;
        }

        return $values;
    }

    /**
     * The libraries a group of source files opens, by a pattern whose first group is the library's file name.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function loadedLibraries(array $paths, string $prefix, string $extension, string $pattern): array
    {
        $libraries = [];
        $files = array_slice(array_filter($paths, fn (string $path): bool => str_starts_with($path, $prefix) && str_ends_with($path, $extension)), 0, self::MAX_SCANNED_FILES);

        foreach ($files as $path) {
            if (preg_match_all($pattern, $this->clone->read($path) ?? '', $matches) > 0) {
                array_push($libraries, ...$matches[1]);
            }
        }

        return array_values(array_unique($libraries));
    }

    /**
     * The native libraries Kotlin and Java code loads with System.loadLibrary().
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function jniLibraries(array $paths, string $prefix): array
    {
        $pattern = '/\bSystem\.loadLibrary\s*\(\s*"([^"]+)"/';

        return array_values(array_unique([
            ...$this->loadedLibraries($paths, $prefix, '.kt', $pattern),
            ...$this->loadedLibraries($paths, $prefix, '.java', $pattern),
        ]));
    }

    /**
     * The crate a library file name stands for: "librustdesk.so", "liblibrustdesk.dylib" and "rustdesk" all
     * name the crate whose library is "librustdesk" (or whose package is "rustdesk").
     *
     * @param  array<string, array<string, mixed>>  $crates
     */
    private function crateNamed(array $crates, string $file): ?string
    {
        $plain = fn (string $name): string => (string) preg_replace('/\Alib(lib)?/', '', str_replace('-', '_', strtolower((string) preg_replace('/\.(so|dll|dylib|a)\z/i', '', basename($name)))));

        foreach ($crates as $id => $crate) {
            if (in_array($plain($file), [$plain((string) $crate['library']), $plain($crate['name'])], true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The part a loaded crate is drawn as: its application when it has one (noted as also a library), or a
     * library part of its own, since another part loads it.
     *
     * @param  array<string, array<string, mixed>>  $crates
     * @param  array<string, array<string, mixed>>  $parts
     */
    private function libraryPart(string $crateId, array $crates, array &$parts, string $loader): string
    {
        $crate = $crates[$crateId];
        $note = "Also the library {$crate['library']}, loaded by {$loader}";

        if (! isset($parts[$crateId])) {
            $parts[$crateId] = $this->part($crate['name'], 'rust', $crate['manifest'], $crate['folder'], ['Rust · library', "Loaded by {$loader}"]);
        } elseif ($crate['binaries'] !== [] && ! in_array($note, $parts[$crateId]['details'], true) && count($parts[$crateId]['details']) < 3) {
            $parts[$crateId]['details'][] = $note;
        }

        return $crateId;
    }

    /**
     * The file that proves a platform shell: an android/ folder with com.android.application, an ios/ folder
     * with an .xcodeproj.
     *
     * @param  list<string>  $paths
     */
    private function nativeShell(array $paths, string $prefix, string $platform): ?string
    {
        foreach ($paths as $path) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            if ($platform === 'ios' && $this->isIosProject($path)) {
                return $path;
            }

            if ($platform === 'android' && preg_match('/\Abuild\.gradle(\.kts)?\z/', basename($path)) === 1 && preg_match('/com\.android\.application/', $this->clone->read($path) ?? '') === 1) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Whether a file is the project of an iOS app in Xcode (a macOS project has another SDK).
     */
    private function isIosProject(string $path): bool
    {
        return str_ends_with($path, '.xcodeproj/project.pbxproj') && str_contains($this->clone->read($path) ?? '', 'SDKROOT = iphoneos');
    }

    /**
     * A folder or name as part of a Mermaid id: "cmd/wtfd" → "cmd_wtfd".
     */
    private static function idPart(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
    }

    /**
     * Whether any file is inside a folder.
     *
     * @param  list<string>  $paths
     */
    private function hasFolder(array $paths, string $prefix): bool
    {
        foreach ($paths as $path) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One part.
     *
     * @param  list<string>  $details
     * @return array{title: string, technology: Technology|null, details: list<string>, folder: string, people: bool, manifest: string}
     */
    private function part(string $title, string $technology, string $manifest, string $folder, array $details, bool $people = false): array
    {
        return [
            'title' => $title,
            'technology' => TechnologyCatalog::make($technology, $manifest),
            'details' => $details,
            'folder' => $folder,
            'people' => $people,
            'manifest' => $manifest,
        ];
    }
}
