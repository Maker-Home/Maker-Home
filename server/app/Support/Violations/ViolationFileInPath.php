<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Contracts\Permissions\LimitedRecord;
use App\Models\Files\StoredFile;
use App\Models\Violations\Violation;
use App\Support\Permissions\HoldingLimit;

/**
 * A file of a violation as a path names it (docs/design.md VIO-2, VIO-9, PRM-1): judged as its violation is,
 * so a steward who reaches the violation under their area reaches its files.
 */
final readonly class ViolationFileInPath implements LimitedRecord
{
    /**
     * @param  Violation  $violation  The violation it belongs to.
     * @param  StoredFile  $file  The file.
     */
    public function __construct(
        public Violation $violation,
        public StoredFile $file,
    ) {}

    /**
     * Whether its violation is under the limits.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        return $this->violation->isUnderLimits($limits);
    }
}
