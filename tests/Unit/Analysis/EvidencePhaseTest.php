<?php

namespace Tests\Unit\Analysis;

use App\Analysis\EvidencePhase;
use PHPUnit\Framework\TestCase;

/**
 * Evidence found in build, packaging, release and CI files is "build"; the product's own code is "run".
 */
class EvidencePhaseTest extends TestCase
{
    public function test_build_packaging_release_and_ci_files_are_build_and_release(): void
    {
        foreach ([
            '.github/patches/apply_flutter_source_patches.sh', 'flutter/build_fdroid.sh', 'flutter/build_ios.sh',
            'res/DEBIAN/postinst', 'res/gen_icon.sh', 'appimage/build-apprun.sh', 'build.py', 'build.rs',
            'Dockerfile', 'docker/Dockerfile.dev', 'Makefile', 'flatpak/rustdesk.json', 'scripts/release.sh',
            '.gitlab-ci.yml', 'install.sh', 'setup.py', 'packaging/windows/installer.nsi', 'debian/rules',
        ] as $path) {
            $this->assertSame(EvidencePhase::BUILD, EvidencePhase::of($path), $path);
        }
    }

    public function test_the_code_of_the_product_is_run_time(): void
    {
        foreach ([
            'src/common.rs', 'src/rendezvous_mediator.rs', 'flutter/lib/models/native_model.dart', 'app/Jobs/AnalyzeRepository.php',
            'analyzer/analyze.py', 'renderers/capture/github.mjs', 'cmd/wtfd/main.go', 'src/builder.go', 'nvm.sh',
        ] as $path) {
            $this->assertSame(EvidencePhase::RUN, EvidencePhase::of($path), $path);
        }
    }
}
