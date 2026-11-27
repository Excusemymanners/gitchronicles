<?php

namespace App\Console\Commands\Concerns;

use App\Support\Role;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For a command that clones, analyses, writes or renders: on the public server it prints why and fails
 * before doing anything. One line in the command class: `use RefusesInPublicRole;`.
 */
trait RefusesInPublicRole
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! Role::canProcess()) {
            $this->components->error('This is the public server: nothing is processed here. Run it on the owner\'s computer.');

            return self::FAILURE;
        }

        return parent::execute($input, $output);
    }
}
