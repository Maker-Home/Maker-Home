<?php

declare(strict_types=1);

namespace App\Http\Resources\Violations;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * The board's review of a violation (VIO-5): its words, and who recorded it and when.
 */
#[Example(['words' => 'Spoke with the person; no further act.', 'reviewedAt' => '2030-05-04T18:30:00Z'])]
final readonly class ViolationReview
{
    /**
     * @param  string  $words  The board's words, such as "Spoke with the person; no further act".
     * @param  ?Reference  $reviewedBy  Who recorded it; null where an integration key or the system did.
     * @param  ?Reference  $reviewedByIntegrationKey  The integration key that recorded it; null otherwise.
     * @param  \DateTimeInterface  $reviewedAt  When it was recorded.
     */
    public function __construct(
        public string $words,
        #[References('person')] public ?Reference $reviewedBy,
        #[References('integrationKey')] public ?Reference $reviewedByIntegrationKey,
        public \DateTimeInterface $reviewedAt,
    ) {}
}
