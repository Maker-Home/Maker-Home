<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Support\Refusal;

/**
 * Whether a registration's pricing level may be changed now by a caller, and until when (docs/design.md
 * EVT-44): the one rule the change asks and the registration's answer gives.
 */
final readonly class PricingLevelChangeRule
{
    /**
     * @param  ?Refusal  $refusal  Why it may not be changed now; null where it may.
     * @param  ?\DateTimeImmutable  $until  The moment after which a person changes it no more; null where no
     *                                      moment is set: for an admin or an instructor, who change it until
     *                                      attendance is submitted, and for an event with no meeting yet.
     */
    public function __construct(
        public ?Refusal $refusal,
        public ?\DateTimeImmutable $until,
    ) {}

    /**
     * Whether it may be changed now.
     */
    public function may(): bool
    {
        return $this->refusal === null;
    }
}
