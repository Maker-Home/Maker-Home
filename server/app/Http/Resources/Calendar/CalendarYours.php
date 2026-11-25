<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Registrations\Registration;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;

/**
 * What an event is to the signed-in caller (docs/design.md EVT-3, EVT-12, POR-8), as the registrations
 * part answers it: the registration they hold that is not canceled, as its own read gives it to them, with its
 * tag, so a client cancels it or acknowledges its no-show from here without reading it (API-26): where it
 * stands, whether they may cancel it themselves now and until when a cancel gives back everything (EVT-8), what
 * it rests on and what rests on it (CERT-5), and, where it is a no-show, where it stands and its appeal (EVT-21,
 * EVT-22). Or else whether they may register now and, where not, what is missing; and, either way, what the
 * event asks that they have still to sign; and whether a payment for seats they bought there is going through;
 * and whether they may take its attendance, as an instructor of it or an admin, as the permission function
 * answers it; and whether a move or a cancel they asked for as an instructor of it would be made at once,
 * nobody being signed up (EVT-11); and whether they may send the people registered a message now, and set its links (EVT-11). Read by its id, it also
 * names the other people the caller may register, adults first, each with whether they may be registered now.
 */
final readonly class CalendarYours
{
    /**
     * @param  ?Registration  $registration  Their registration that is not canceled, as its own read gives it to them, with the read's tag; null for none.
     * @param  bool  $mayRegister  Whether registering for themselves now would pass every check before the payment.
     * @param  ?CalendarMissing  $missing  What keeps them from registering now; null where they may, or are registered.
     * @param  list<CalendarToSign>  $toSign  What the event asks the caller to sign that they have not: the agreements its place requires where it asks them, then each agreement its course asks, each by its document, its current version and that version's title. Empty where nothing is left to sign.
     * @param  bool  $paymentUnderWay  Whether a purchase of seats at this event that they started has a charge not settled; while it has, they may not register.
     * @param  ?WaitlistEntry  $waitlistEntry  Their place on the event's waitlist that has not ended; null for none.
     * @param  bool  $mayTakeAttendance  Whether they may take its attendance now: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that takes every event's.
     * @param  bool  $maySubmitAttendance  Whether they may submit its attendance now (`submitEventAttendance`), as they may take it: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that submits every event's.
     * @param  bool  $mayMoveOrCancel  Whether any move or a cancel of it that they asked for now would be made at once: they may ask for one, as one of its instructors, nobody is signed up for it and no meeting of it has started. False where somebody is signed up, so any request would wait for an admin; where a meeting has started, so a cancel, or a move of its area or of a meeting that has started, would wait for an admin, while a move of the meetings still to come alone is made at once; and where they may make none.
     * @param  bool  $mayMessage  Whether they may send the people registered for it a message now, as the permission function answers it for this event: as one of its instructors while their reach over the class lasts, with their roles' powers live and a token that carries their roles, or by a role that messages every event's; false for a canceled event. Worked out at the moment of the answer.
     * @param  ?list<CalendarOther>  $others  The other people the caller may register, the people of their household and the children they are guardian of, adults first and then by name, at most 25, each with whether registering them now would pass every check asked of them alone, and what is missing; empty for a caller who may register nobody else. Given by the read of the event alone, and left out of a list's rows.
     * @param  bool  $maySetLinks  Whether they may set its links now, as the permission function answers it for this event and as setting them asks it: as one of its instructors while their reach over the class lasts, with their roles' powers live and a token that carries their roles, or by a role that sets every event's; false for a canceled event. Worked out at the moment of the answer.
     */
    public function __construct(
        public ?Registration $registration,
        public bool $mayRegister,
        public ?CalendarMissing $missing,
        public array $toSign,
        public bool $paymentUnderWay,
        public ?WaitlistEntry $waitlistEntry,
        public bool $mayTakeAttendance,
        public bool $maySubmitAttendance,
        public bool $mayMoveOrCancel,
        #[Derived] public bool $mayMessage = false,
        #[Derived] public bool $maySetLinks = false,
        #[MayBeLeftOut] public ?array $others = null,
    ) {}
}
