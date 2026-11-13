<?php

declare(strict_types=1);

namespace App\Http\Resources\Backups;

use App\Enums\Backups\BackupOutcome;

/**
 * The last tested restore, as the API gives it (docs/design.md OPS-35, OPS-36): when it ended, and
 * whether the restore held.
 */
final readonly class LastRestoreTest
{
    /**
     * @param  \DateTimeInterface  $finishedAt  When it ended.
     * @param  BackupOutcome  $outcome  Whether the restore held and every check passed.
     */
    public function __construct(
        public \DateTimeInterface $finishedAt,
        public BackupOutcome $outcome,
    ) {}
}
