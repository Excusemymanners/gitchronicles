<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by every entry point that would start processing (clone, analysis, AI, media) on the public server,
 * which only shows what the owner's computer uploaded.
 */
class ProcessingDisabled extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Processing is disabled on the public server: repositories are processed on the owner\'s computer.');
    }
}
