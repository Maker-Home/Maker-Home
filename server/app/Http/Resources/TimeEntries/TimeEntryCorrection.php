<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;

/**
 * The last correction of a time entry (docs/design.md INS-2): why, when, and who made it.
 */
final readonly class TimeEntryCorrection
{
    /**
     * @param  string  $reason  Why it was corrected.
     * @param  \DateTimeInterface  $correctedAt  When.
     * @param  ?PersonSummary  $correctedBy  Who; left out to a caller who may not see their name.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $correctedAt,
        #[MayBeLeftOut] public ?PersonSummary $correctedBy,
    ) {}
}
