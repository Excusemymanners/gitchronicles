<?php

namespace Tests\Unit\Diagrams;

use App\Diagrams\ComposeFile;
use PHPUnit\Framework\TestCase;

/**
 * The part of YAML a compose file uses, read without a YAML library.
 */
class ComposeFileTest extends TestCase
{
    public function test_services_with_their_image_build_depends_on_networks_and_environment_are_read(): void
    {
        $yaml = <<<'YAML'
            # The voting app
            services:
              vote:
                build: ./vote
                depends_on:
                  redis:
                    condition: service_healthy
                networks: [front-tier, back-tier]
              worker:
                build:
                  context: ./worker
                depends_on:
                  - redis
                  - db
                environment:
                  - DATABASE_URL=postgres://db:5432/votes
              db:
                image: "postgres:15-alpine"
                environment:
                  POSTGRES_USER: postgres
            networks:
              front-tier:
            YAML;

        $services = ComposeFile::parse($yaml)['services'];

        $this->assertSame('./vote', $services['vote']['build']);
        $this->assertSame(['redis'], array_keys($services['vote']['depends_on']));
        $this->assertSame(['front-tier', 'back-tier'], $services['vote']['networks']);
        $this->assertSame('./worker', $services['worker']['build']['context']);
        $this->assertSame(['redis', 'db'], $services['worker']['depends_on']);
        $this->assertSame(['DATABASE_URL=postgres://db:5432/votes'], $services['worker']['environment']);
        $this->assertSame('postgres:15-alpine', $services['db']['image']);
        $this->assertSame(['POSTGRES_USER' => 'postgres'], $services['db']['environment']);
    }
}
