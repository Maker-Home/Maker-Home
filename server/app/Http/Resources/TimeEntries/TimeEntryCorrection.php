<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * The last correction of a time entry (docs/design.md INS-2): why, when, and who made it.
 */
final readonly class TimeEntryCorrection
{
    /**
     * @param  string  $reason  Why it was corrected.
     * @param  \DateTimeInterface  $correctedAt  When.
     * @param  ?PersonSummary  $correctedBy  Who; left out to a caller who may not see their name, and where a key corrected it.
     * @param  ?PublicId  $correctedByIntegrationKeyId  The integration key that corrected it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $correctedAt,
        #[MayBeLeftOut] public ?PersonSummary $correctedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $correctedByIntegrationKeyId,
    ) {}
}
