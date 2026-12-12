<?php

namespace Tests\Feature\PublicServer;

use App\Actions\AddRepository;
use App\Actions\ReprocessRepository;
use App\Actions\UpdateRepository;
use App\Enums\ProcessingTrigger;
use App\Exceptions\ProcessingDisabled;
use App\Jobs\CollectReadmePictures;
use App\Jobs\GenerateConsultingReport;
use App\Jobs\GenerateMedia;
use App\Jobs\ProcessRepository;
use App\Models\Repository;
use App\Models\User;
use App\Support\Role;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * On the public server nothing is processed: every route, command, action and job that would start a clone,
 * an analysis, an AI call or a render refuses (GITCHRONICLE_ROLE=public). The other roles are unchanged.
 */
class RoleGatingTest extends TestCase
{
    use RefreshDatabase;

    private function becomePublicServer(): void
    {
        config(['gitchronicle.role' => Role::PUBLIC]);
    }

    public function test_the_default_role_processes_and_an_unknown_one_stops_the_application(): void
    {
        $this->assertTrue(Role::canProcess());

        config(['gitchronicle.role' => 'publik']);

        $this->expectException(InvalidArgumentException::class);
        Role::current();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function processingRoutes(): array
    {
        return [
            'add' => ['post', '/repositories'],
            'retry' => ['post', '/repositories/1/retry'],
            'check updates' => ['post', '/repositories/1/check-updates'],
            'regenerate' => ['post', '/repositories/1/regenerate'],
            'media' => ['post', '/repositories/1/media/generate'],
            'consulting' => ['post', '/repositories/1/consulting'],
            'webhook' => ['post', '/webhooks/github'],
        ];
    }

    #[DataProvider('processingRoutes')]
    public function test_a_processing_route_does_not_exist_on_the_public_server(string $method, string $uri): void
    {
        Bus::fake();
        $this->becomePublicServer();
        $repository = Repository::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->call($method, str_replace('/1/', "/{$repository->getRouteKey()}/", $uri), ['url' => 'https://github.com/a/b'])->assertNotFound();

        Bus::assertNothingDispatched();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function processingCommands(): array
    {
        return [
            ['repositories:process'],
            ['repositories:check-updates'],
            ['repositories:consult'],
            ['repositories:readme-pictures'],
            ['repositories:document'],
            ['repositories:media'],
            ['repositories:diagrams'],
            ['gitchronicle:benchmark'],
        ];
    }

    #[DataProvider('processingCommands')]
    public function test_a_processing_command_refuses_on_the_public_server(string $command): void
    {
        Bus::fake();
        $this->becomePublicServer();

        $definition = $this->app->make(Kernel::class)->all()[$command]->getDefinition();

        $this->artisan($command, $definition->hasArgument('repository') ? ['repository' => 1] : [])->assertFailed();

        Bus::assertNothingDispatched();
    }

    public function test_the_actions_and_jobs_refuse_on_the_public_server(): void
    {
        Bus::fake();
        $repository = Repository::factory()->create();
        $user = User::factory()->create();
        $this->becomePublicServer();

        $calls = [
            fn () => app(AddRepository::class)->handle($user, 'https://github.com/octocat/hello'),
            fn () => app(ReprocessRepository::class)->handle($repository),
            fn () => app(UpdateRepository::class)->handle($repository, ProcessingTrigger::Manual),
            fn () => (new ProcessRepository($repository, ProcessingTrigger::Add))->handle(),
            fn () => app()->call([new GenerateMedia($repository), 'handle']),
            fn () => app()->call([new GenerateConsultingReport($repository), 'handle']),
            fn () => GenerateConsultingReport::queueFor($repository),
            fn () => app()->call([new CollectReadmePictures($repository), 'handle']),
        ];

        foreach ($calls as $index => $call) {
            try {
                $call();
                $this->fail("Entry point {$index} ran on the public server.");
            } catch (ProcessingDisabled) {
                $this->assertTrue(true);
            }
        }

        Bus::assertNothingDispatched();
        $this->assertSame(0, Repository::where('url', 'https://github.com/octocat/hello')->count());
    }

    public function test_the_public_server_closes_registration_forces_ai_off_and_hides_the_state_buttons(): void
    {
        $this->becomePublicServer();

        $this->get('/register')->assertNotFound();

        $repository = Repository::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->assertFalse($admin->can('retry', $repository));
        $this->assertFalse($admin->can('regenerate', $repository));
        $this->assertFalse($admin->can('generateMedia', $repository));
        $this->assertTrue($admin->can('delete', $repository));
    }

    public function test_the_worker_role_processes_like_the_full_one(): void
    {
        config(['gitchronicle.role' => Role::WORKER]);

        $this->assertTrue(Role::canProcess());
        $this->assertTrue(Role::isWorker());

        $this->post('/repositories', ['url' => 'https://github.com/octocat/hello'])->assertRedirect(route('login'));
    }
}
