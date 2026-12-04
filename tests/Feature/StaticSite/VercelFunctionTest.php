<?php

namespace Tests\Feature\StaticSite;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The Vercel request function (deploy/vercel, plain Node) has its own tests, run by Node against a fake GitHub API
 * on 127.0.0.1 (no network): validation, every daily limit, the honeypot, joining an open request, the published
 * shortcut and the status with and without its token. This test runs them with the PHP suite.
 */
class VercelFunctionTest extends TestCase
{
    public function test_the_request_function_passes_its_node_tests(): void
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $process = new Process([$node, '--test', base_path('deploy/vercel/tests/requests.test.js')], base_path(), ['NO_COLOR' => '1']);
        $process->setTimeout(120)->run();

        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        $this->assertMatchesRegularExpression('/^# fail 0$/m', $process->getOutput());
    }
}
