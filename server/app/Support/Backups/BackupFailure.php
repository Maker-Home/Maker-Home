<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * A backup or a restore test could not go on (docs/design.md OPS-3, OPS-35): a tool that failed, a file
 * that does not decrypt, a check that did not hold. Its message is written for an admin, is recorded on
 * the run's row and logged, and so carries no secret: never a key, a password or a line of the data.
 */
final class BackupFailure extends \RuntimeException {}
