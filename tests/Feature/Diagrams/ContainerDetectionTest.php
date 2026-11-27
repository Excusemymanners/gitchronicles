<?php

namespace Tests\Feature\Diagrams;

use App\Diagrams\ArchitectureDiagramBuilder;
use App\Models\CodeLink;
use App\Models\Module;
use App\Models\Repository;
use App\Models\RepositoryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Containers of projects that are not web apps, from what each ecosystem declares: a Rust program loaded by
 * its Flutter interface and Android shell (the shape of rustdesk), compose services, Go main packages.
 */
class ContainerDetectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rust_core_with_a_flutter_interface_and_an_android_shell(): void
    {
        $repository = Repository::factory()->ready()->create(['name' => 'rustdesk']);
        $this->cloneFiles($repository, [
            'Cargo.toml' => "[package]\nname = \"rustdesk\"\n\n[lib]\nname = \"librustdesk\"\ncrate-type = [\"cdylib\", \"staticlib\", \"rlib\"]\n\n[[bin]]\nname = \"service\"\npath = \"src/service.rs\"\n\n[dependencies]\nflutter_rust_bridge = { version = \"=1.80\", optional = true }\n",
            'src/main.rs' => "fn main() {}\n",
            'libs/scrap/Cargo.toml' => "[package]\nname = \"scrap\"\n",
            'libs/scrap/src/lib.rs' => "pub fn capture() {}\n",
            'flutter/pubspec.yaml' => "name: flutter_hbb\ndependencies:\n  flutter:\n    sdk: flutter\n  flutter_rust_bridge: \"1.80.1\"\n",
            'flutter/lib/models/native_model.dart' => "final lib = DynamicLibrary.open('librustdesk.so');\n",
            'flutter/android/app/build.gradle' => "plugins {\n    id \"com.android.application\"\n    id \"dev.flutter.flutter-gradle-plugin\"\n}\n",
            'flutter/android/app/src/main/kotlin/ffi.kt' => "object FFI { init { System.loadLibrary(\"rustdesk\") } }\n",
            'flutter/linux/CMakeLists.txt' => "project(runner)\n",
            'flutter/macos/Runner.xcodeproj/project.pbxproj' => "SDKROOT = macosx;\n",
        ]);
        $src = Module::factory()->for($repository)->create(['path' => 'src', 'name' => 'src', 'file_count' => 1, 'line_count' => 300]);
        $client = RepositoryFile::factory()->for($repository)->for($src)->create(['path' => 'src/client.rs', 'language' => 'Rust', 'lines' => 300]);
        CodeLink::factory()->create(['repository_file_id' => $client->id, 'kind' => 'connects', 'target' => 'server:rendezvous', 'excerpt' => 'check_port(host, RENDEZVOUS_PORT)']);

        $diagrams = $this->build($repository);
        $containers = $diagrams['container']['mermaid'];

        $this->assertStringContainsString('<b>rustdesk</b><br>Rust<br>Programs: rustdesk, service<br>Also the library librustdesk, loaded by the Flutter app', $containers);
        $this->assertStringContainsString('<b>Flutter app</b><br>Dart · Flutter<br>For Android, Linux, macOS', $containers);
        $this->assertStringContainsString('user -->|"Uses"| flutter_flutter', $containers);
        $this->assertStringContainsString('flutter_flutter -->|"Calls through FFI"| rs_rustdesk', $containers);
        $this->assertStringContainsString('flutter_flutter_android -->|"Hosts"| flutter_flutter', $containers);
        $this->assertStringContainsString('flutter_flutter_android -->|"Calls through JNI"| rs_rustdesk', $containers);
        $this->assertStringContainsString('rs_rustdesk -->|"Connects to"| ext_rendezvous', $containers);
        // A library crate nobody loads, and a macOS project, are not containers.
        $this->assertStringNotContainsString('rs_scrap', $containers);
        $this->assertStringNotContainsString('iOS app', $containers);
        $this->assertStringContainsString('system -->|"Connects to"| ext_rendezvous', $diagrams['context']['mermaid']);
        $this->assertStringContainsString('user -->|"Uses"| system', $diagrams['context']['mermaid']);
    }

    public function test_compose_services_are_containers_connected_by_depends_on_and_their_environment(): void
    {
        $repository = Repository::factory()->ready()->create(['name' => 'voting-app']);
        $this->cloneFiles($repository, [
            'docker-compose.images.yml' => "services:\n  vote:\n    image: dockersamples/examplevotingapp_vote\n  worker:\n    image: dockersamples/examplevotingapp_worker\n",
            'docker-compose.yml' => "services:\n  vote:\n    build: ./vote\n    depends_on:\n      - redis\n  worker:\n    build:\n      context: ./worker\n    environment:\n      - DATABASE_URL=postgres://db:5432/votes\n      - REDIS_HOST=redis\n  redis:\n    image: redis:alpine\n  db:\n    image: postgres:15-alpine\n",
            'vote/requirements.txt' => "flask\nredis\n",
            'vote/app.py' => "app = Flask(__name__)\n",
            'worker/Worker.csproj' => "<Project />\n",
            'worker/Program.cs' => "class Program {}\n",
        ]);

        $containers = $this->build($repository)['container']['mermaid'];

        $this->assertStringContainsString('-->|"Reads and writes"| store_redis', $containers);
        // The Flask app's own requirements already connect it to Redis; depends_on adds nothing new.
        $this->assertStringContainsString('p1_app -->|"Uses"| store_redis', $containers);
        $this->assertStringContainsString('<b>worker</b><br>.NET<br>Built from worker/', $containers);
        $this->assertStringContainsString('svc_worker -->|"Reads and writes"| store_postgresql', $containers);
        $this->assertStringContainsString('svc_worker -->|"Reads and writes"| store_redis', $containers);
        // The same services in a compose file of ready-made images are not drawn twice.
        $this->assertStringNotContainsString('examplevotingapp', $containers);
        $this->assertStringNotContainsString('svc_vote', $containers);
    }

    public function test_a_compose_environment_with_nested_values_and_empty_keys_does_not_break_the_detection(): void
    {
        $repository = Repository::factory()->ready()->create(['name' => 'nested-env']);
        $this->cloneFiles($repository, [
            'docker-compose.yml' => "services:\n  api:\n    build: ./api\n    environment:\n      REDIS_HOST: redis\n      FEATURES:\n        - a\n        - b\n      LIMITS:\n        cpu: 2\n      DEBUG: true\n      PORT: 8080\n      EMPTY:\n  redis:\n    image: redis:alpine\n",
            'api/package.json' => '{"name":"api","scripts":{"start":"node server.js"}}',
            'api/server.js' => "require('http').createServer().listen(8080);\n",
        ]);

        $containers = $this->build($repository)['container']['mermaid'];

        $this->assertStringContainsString('store_redis', $containers);
    }

    public function test_every_go_main_package_is_a_program(): void
    {
        $repository = Repository::factory()->ready()->create(['name' => 'wtf']);
        $this->cloneFiles($repository, [
            'go.mod' => "module github.com/benbjohnson/wtf\n\ngo 1.21\n",
            'cmd/wtfd/main.go' => "package main\n\nfunc main() {}\n",
            'cmd/wtf/main.go' => "package main\n\nfunc main() {}\n",
            'http/server.go' => "package http\n",
        ]);

        $containers = $this->build($repository)['container']['mermaid'];

        $this->assertStringContainsString('go_cmd_wtfd@{', $containers);
        $this->assertStringContainsString('<b>wtfd</b><br>Go · main package', $containers);
        $this->assertStringContainsString('<b>wtf</b><br>Go · main package', $containers);
        // The module itself is not a third box next to its programs.
        $this->assertStringNotContainsString('p1_app', $containers);
    }

    /**
     * Build the diagrams and key them by type.
     *
     * @return array<string, array{mermaid: string, meta: array<string, mixed>}>
     */
    private function build(Repository $repository): array
    {
        return collect(app(ArchitectureDiagramBuilder::class)->build($repository))->mapWithKeys(fn (array $diagram): array => [$diagram['type']->value => $diagram])->all();
    }

    /**
     * Write files into the clone and record them as files of the analysis.
     *
     * @param  array<string, string>  $files  path => contents
     */
    private function cloneFiles(Repository $repository, array $files): void
    {
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname("{$repository->clonePath()}/{$path}"));
            File::put("{$repository->clonePath()}/{$path}", $contents);
            RepositoryFile::factory()->for($repository)->create(['path' => $path, 'language' => null]);
        }
    }
}
