<?php

namespace App\Sync;

use RuntimeException;

/**
 * A bundle that cannot be imported: unknown schema version, a missing table, a file that does not match its sha256.
 */
class BundleRejected extends RuntimeException {}
