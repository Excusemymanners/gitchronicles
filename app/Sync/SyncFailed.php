<?php

namespace App\Sync;

use RuntimeException;

/**
 * The public server could not be reached or answered with an error. The message never contains the token.
 */
class SyncFailed extends RuntimeException {}
