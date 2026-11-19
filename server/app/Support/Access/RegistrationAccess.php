<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\EventGround\RegistrationState;
use App\Services\Access\AccessDecision;
use App\Support\EventGround\EventAccess;
use App\Support\Events\MeetingSpan;

/**
 * One registration as the access decision reads it at a scan (docs/design.md EVT-34, EVT-35, EVT-36, P6):
 * where it stands, whether its class is canceled, whether the address its confirmation went to is
 * proven, whether it is refunded, what its class lets its holder into, and the class's meetings. Every
 * fact is read from the registration's and the event's own moments and from the ledger as they stand at
 * the scan, so a move, a cancel and a refund need no step of their own. It decides nothing:
 * {@see AccessDecision} does. Read only through {@see AccessRegistrations}.
 */
final readonly class RegistrationAccess
{
    /**
     * @param  int  $registrationKey  The registration's row key.
     * @param  RegistrationState  $state  Where it stands, from its moments.
     * @param  bool  $eventCanceled  Whether its class is canceled.
     * @param  bool  $refunded  Whether everything paid for its lines has gone back, by a refund on the
     *                          ledger or by a void into credit, and something had been paid. A refund on
     *                          its way counts for nothing until it is on the ledger (EVT-35).
     * @param  bool  $addressProven  Whether the address its confirmation went to is proven: by the press of
     *                               the button in it, or because the purchase that made it was started by
     *                               a person signed in.
     * @param  EventAccess  $access  The places its class names, and the window around each meeting.
     * @param  list<MeetingSpan>  $meetings  The class's meetings, the first first.
     */
    public function __construct(
        public int $registrationKey,
        public RegistrationState $state,
        public bool $eventCanceled,
        public bool $refunded,
        public bool $addressProven,
        public EventAccess $access,
        public array $meetings,
    ) {}
}
