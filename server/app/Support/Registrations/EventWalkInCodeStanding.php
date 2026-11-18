<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Models\Registrations\Registration;

/**
 * Where an event walk-in code stands now (docs/design.md EVT-40), with the registration made with it once
 * it is used, and who is paying for its seat while it is being paid for.
 */
final readonly class EventWalkInCodeStanding
{
    /**
     * @param  EventWalkInCodeStatus  $status  Where it stands.
     * @param  ?Registration  $registration  The confirmed registration made with it, for one used; null for any other.
     * @param  list<?int>  $payers  For one being paid for, the row key of the person each open purchase is
     *                              bought by, null for a buyer not signed in, and of the person each
     *                              registration not yet confirmed is for; empty for any other.
     */
    public function __construct(
        public EventWalkInCodeStatus $status,
        public ?Registration $registration,
        public array $payers = [],
    ) {}

    /**
     * Whether the code is the person's own: being paid for by them alone, or used by their registration.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function isOwnedBy(int $personKey): bool
    {
        return match ($this->status) {
            EventWalkInCodeStatus::Used => $this->registration?->person_id === $personKey,
            EventWalkInCodeStatus::Paying => $this->payers !== [] && array_unique($this->payers) === [$personKey],
            default => false,
        };
    }
}
