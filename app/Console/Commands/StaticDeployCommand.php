<?php

namespace App\Console\Commands;

use App\StaticSite\VercelDeployer;
use App\Support\Role;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * Deploy the exported static site to Vercel (VercelDeployer), on the owner's computer:
 *
 *     php artisan static:export && php artisan static:deploy
 *
 * It says first how much changed since the last deploy: only those files are uploaded.
 */
#[Signature('static:deploy')]
#[Description('Deploy the exported static site to Vercel (vercel deploy --prebuilt --prod)')]
class StaticDeployCommand extends Command
{
    public function handle(VercelDeployer $deployer): int
    {
        if (! Role::canProcess()) {
            $this->components->error('static:deploy runs on the owner\'s computer, not on the public server.');

            return self::FAILURE;
        }

        $changes = $deployer->changes();
        $this->components->twoColumnDetail('Changed since the last deploy', "{$changes['files']} file(s), ".Number::fileSize($changes['bytes'], 1));

        if ($changes['bytes'] > VercelDeployer::HOBBY_UPLOAD_BYTES) {
            $this->components->warn('More than 100 MB changed: Vercel Hobby may refuse the upload. Publish a few repositories at a time.');
        }

        try {
            $url = $deployer->deploy();
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Deployed: {$url}");

        return self::SUCCESS;
    }
}
