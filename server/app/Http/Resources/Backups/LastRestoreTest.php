<?php

declare(strict_types=1);

namespace App\Http\Resources\Backups;

use App\Enums\Backups\BackupOutcome;
use App\Support\Contract\Example;

/**
 * The last tested restore, as the API gives it (OPS-35, OPS-36): when it ended, and
 * whether the restore held.
 */
#[Example(['finishedAt' => '2030-05-01T08:00:00Z', 'outcome' => 'succeeded'])]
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
