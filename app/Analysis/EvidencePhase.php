<?php

namespace App\Analysis;

/**
 * When a piece of evidence (a program started, a service called, a store used) matters, judged by the file
 * it was found in: "build" for the files that build, package, release or test-run the project (CI workflows,
 * Dockerfiles, Makefiles, build scripts, packaging folders, installers), "run" for everything else — the code
 * that runs when someone uses the product.
 *
 * The diagrams draw run-time evidence only: git started by a release script, or ImageMagick called by an
 * icon generator, say nothing about what the product does.
 */
final class EvidencePhase
{
    public const RUN = 'run';

    public const BUILD = 'build';

    /**
     * Folders (at any depth, any letter case) that hold build, packaging, release or CI files.
     */
    public const BUILD_FOLDERS = [
        '.github', '.gitlab', '.circleci', '.buildkite', '.devcontainer', 'ci', '.ci',
        'scripts', 'script', 'res', 'packaging', 'installer', 'installers',
        'flatpak', 'appimage', 'fastlane', 'debian', 'snap', 'rpm', 'msi', 'nsis', 'homebrew',
    ];

    /**
     * File names of build, packaging, release and CI files: Dockerfiles, Makefiles, build.*, build_* and
     * build-* scripts, release and install scripts, CI configuration files, installer definitions.
     */
    private const BUILD_FILE = '/\A(
        (Docker|Container)file([._-].*)?|.*\.dockerfile|
        (GNU)?[Mm]akefile|.*\.mk|CMakeLists\.txt|.*\.cmake|meson\.build|[Jj]ustfile|Taskfile.*|Rakefile|
        build([._-].*)?|release([._-].*)?|publish([._-].*)?|install([._-].*)?\.(sh|ps1|bat)|setup\.(py|sh)|
        \.gitlab-ci\.ya?ml|\.travis\.ya?ml|azure-pipelines\.ya?ml|appveyor\.ya?ml|Jenkinsfile|
        .*\.(nsi|iss|wxs)
    )\z/x';

    /**
     * The phase of the evidence found in a file.
     */
    public static function of(string $path): string
    {
        return self::isBuildAndRelease($path) ? self::BUILD : self::RUN;
    }

    /**
     * Whether a file builds, packages, releases or test-runs the project instead of being part of what runs.
     */
    public static function isBuildAndRelease(string $path): bool
    {
        $folders = explode('/', strtolower($path));
        $name = basename($path);
        array_pop($folders);

        return array_intersect($folders, self::BUILD_FOLDERS) !== [] || preg_match(self::BUILD_FILE, $name) === 1;
    }
}
