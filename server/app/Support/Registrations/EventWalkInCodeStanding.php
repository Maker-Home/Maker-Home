<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Models\Registrations\Registration;

/**
 * Where an event walk-in code stands now (docs/design.md EVT-40), with the registrations made with it once
 * it is used, and who is paying for its seats while they are being paid for.
 */
final readonly class EventWalkInCodeStanding
{
    /**
     * @param  EventWalkInCodeStatus  $status  Where it stands.
     * @param  list<Registration>  $registrations  The confirmed registrations made with it, in the order made, for one used; empty for any other.
     * @param  list<?int>  $payers  For one being paid for, the row key of the person each open purchase is
     *                              bought by, null for a buyer not signed in, and of whoever registered
     *                              each registration not yet confirmed, null for an integration key;
     *                              empty for any other.
     */
    public function __construct(
        public EventWalkInCodeStatus $status,
        public array $registrations = [],
        public array $payers = [],
    ) {}

    /**
     * Whether the code is the person's own: being paid for by them alone, or used by a registration made
     * with it that is for them or that they registered, as a guardian registers a child.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function isOwnedBy(int $personKey): bool
    {
        return match ($this->status) {
            EventWalkInCodeStatus::Used => array_any($this->registrations, static fn (Registration $registration): bool => $registration->person_id === $personKey || $registration->registered_by_person_id === $personKey),
            EventWalkInCodeStatus::Paying => $this->payers !== [] && array_unique($this->payers) === [$personKey],
            default => false,
        };
    }
}
