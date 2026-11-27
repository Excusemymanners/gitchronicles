<?php

namespace App\Support;

use App\Exceptions\ProcessingDisabled;
use InvalidArgumentException;

/**
 * Which of the three roles of the code base this installation plays (config gitchronicle.role, set by
 * GITCHRONICLE_ROLE): "full" (everything), "public" (the online server: only shows what was published to it)
 * and "worker" (the owner's computer: full, plus the sync with the public server).
 *
 * The role is read from the configuration every time, never kept, so a test can switch it.
 * Every entry point that would clone, analyse, write with AI or render media asks canProcess() or calls
 * refuseProcessing(): on the public server nothing of that kind ever runs.
 */
final class Role
{
    public const FULL = 'full';

    public const PUBLIC = 'public';

    public const WORKER = 'worker';

    /**
     * The configured role. An unknown value stops the application: a typo must never turn the public
     * server into a full one.
     */
    public static function current(): string
    {
        $role = (string) config('gitchronicle.role', self::FULL);

        if (! in_array($role, [self::FULL, self::PUBLIC, self::WORKER], true)) {
            throw new InvalidArgumentException("GITCHRONICLE_ROLE must be full, public or worker, \"{$role}\" given.");
        }

        return $role;
    }

    public static function isPublic(): bool
    {
        return self::current() === self::PUBLIC;
    }

    public static function isWorker(): bool
    {
        return self::current() === self::WORKER;
    }

    /**
     * Whether this installation may clone, analyse, write documentation or render media: everything but the public server.
     */
    public static function canProcess(): bool
    {
        return ! self::isPublic();
    }

    /**
     * Whether visitors may create an account: configured, and never on the public server (the owner logs in as admin).
     */
    public static function registrationOpen(): bool
    {
        return (bool) config('gitchronicle.auth.registration_open') && ! self::isPublic();
    }

    /**
     * Stop here when this installation is the public server.
     *
     * @throws ProcessingDisabled
     */
    public static function refuseProcessing(): void
    {
        if (! self::canProcess()) {
            throw new ProcessingDisabled;
        }
    }
}
