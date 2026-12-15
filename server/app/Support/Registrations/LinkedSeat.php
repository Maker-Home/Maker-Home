<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\RegistrationLink;

/**
 * A registration linked to another (docs/design.md CERT-5, EVT-7): a cancel of the one cancels this one
 * with it. Worked out when asked and never stored (P6).
 */
final readonly class LinkedSeat
{
    /**
     * @param  SessionSeat  $seat  The linked registration's seat.
     * @param  RegistrationLink  $link  Whether it rests on the other, or the other rests on it.
     */
    public function __construct(
        public SessionSeat $seat,
        public RegistrationLink $link,
    ) {}
}
