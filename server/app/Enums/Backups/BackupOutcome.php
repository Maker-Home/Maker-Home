<?php

declare(strict_types=1);

namespace App\Enums\Backups;

/**
 * How a backup or a restore test ended (docs/design.md OPS-36).
 */
enum BackupOutcome: string
{
    /** It did all it was asked, and every check held. */
    case Succeeded = 'succeeded';

    /** It stopped, or a check did not hold; the row says why. */
    case Failed = 'failed';
}
