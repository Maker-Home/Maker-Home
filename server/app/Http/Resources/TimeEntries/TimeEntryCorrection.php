<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;

/**
 * The last correction of a time entry (INS-2): why, when, and who made it.
 */
#[Example(['reason' => 'Forgot to press End session.', 'correctedAt' => '2030-05-04T18:30:00Z'])]
final readonly class TimeEntryCorrection
{
    /**
     * @param  string  $reason  Why it was corrected.
     * @param  \DateTimeInterface  $correctedAt  When.
     * @param  ?Reference  $correctedBy  Who; left out to a caller not signed in, and where a key corrected it.
     * @param  ?Reference  $correctedByIntegrationKey  The integration key that corrected it, where a key did; null otherwise.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $correctedAt,
        #[MayBeLeftOut] #[References('person')] public ?Reference $correctedBy,
        #[References('integrationKey')] public ?Reference $correctedByIntegrationKey,
    ) {}
}
