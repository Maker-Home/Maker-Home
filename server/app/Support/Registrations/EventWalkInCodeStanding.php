<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Models\Registrations\Registration;

/**
 * Where an event walk-in code stands now (docs/design.md EVT-40), with the registration made with it once
 * it is used.
 */
final readonly class EventWalkInCodeStanding
{
    /**
     * @param  EventWalkInCodeStatus  $status  Where it stands.
     * @param  ?Registration  $registration  The confirmed registration made with it, for one used; null for any other.
     */
    public function __construct(
        public EventWalkInCodeStatus $status,
        public ?Registration $registration,
    ) {}
}
