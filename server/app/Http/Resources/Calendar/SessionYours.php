<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Registrations\Registration;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * What a session is to the signed-in caller (EVT-3, EVT-12, POR-8), as the registrations
 * part answers it: the registration they hold that is not canceled, as its own read gives it to them, with its
 * tag, so a client cancels it or acknowledges its no-show from here without reading it (API-26): where it
 * stands, whether they may cancel it themselves now and until when a cancel gives back everything (EVT-8), what
 * it rests on and what rests on it (CERT-5), and, where it is a no-show, where it stands and its appeal (EVT-21,
 * EVT-22). Or else whether they may register now and, where not, what is missing; and, either way, what the
 * session asks that they have still to sign; and whether a payment for seats they bought there is going through;
 * and whether they may take its attendance, as an instructor of it or an admin, as the permission function
 * answers it; and whether a move or a cancel they asked for as an instructor of it would be made at once,
 * nobody being signed up (EVT-11); and whether they may send the people registered a message now, and set its links (EVT-11). Read by its id, it also
 * names the other people the caller may register, adults first, each with whether they may be registered now, and
 * the caller's own reimbursement requests on it, so a teaching card reads the class in one call (POR-12).
 */
#[Example(['mayRegister' => true, 'paymentUnderWay' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false])]
final readonly class SessionYours
{
    /**
     * @param  ?Registration  $registration  Their registration that is not canceled, as its own read gives it to them, with the read's tag; null for none.
     * @param  bool  $mayRegister  Whether registering for themselves now would pass every check before the payment.
     * @param  ?SessionMissing  $missing  What keeps them from registering now; null where they may, or are registered.
     * @param  list<SessionToSign>  $toSign  What the session asks the caller to sign that they have not: the agreements its place requires where it asks them, then each agreement its program asks, each by its document, its current version and that version's title. Empty where nothing is left to sign.
     * @param  bool  $paymentUnderWay  Whether a purchase of seats at this session that they started has a charge not settled; while it has, they may not register.
     * @param  ?WaitlistEntry  $waitlistEntry  Their place on the session's waitlist that has not ended; null for none.
     * @param  bool  $mayTakeAttendance  Whether they may take its attendance now: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that takes every session's.
     * @param  bool  $maySubmitAttendance  Whether they may submit its attendance now (`submitSessionAttendance`), as they may take it: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that submits every session's.
     * @param  bool  $mayMoveOrCancel  Whether any move or a cancel of it that they asked for now would be made at once: they may ask for one, as one of its instructors, nobody is signed up for it and it has not started. False where somebody is signed up, or it has started, so any request would wait for an admin; and where they may make none.
     * @param  bool  $mayMessage  Whether they may send the people registered for it a message now, as the permission function answers it for this session: as one of its instructors while their reach over the session lasts, with their roles' powers live and a token that carries their roles, or by a role that messages every session's; false for a canceled session. Worked out at the moment of the answer.
     * @param  ?list<SessionOther>  $others  The other people the caller may register, the people of their household and the children they are guardian of, adults first and then by name, at most 25, each with whether registering them now would pass every check asked of them alone, and what is missing; empty for a caller who may register nobody else. Given by the read of the session alone, and left out of a list's rows.
     * @param  bool  $maySetLinks  Whether they may set its links now, as the permission function answers it for this session and as setting them asks it: as one of its instructors while their reach over the session lasts, with their roles' powers live and a token that carries their roles, or by a role that sets every session's; false for a canceled session. Worked out at the moment of the answer.
     * @param  ?list<ReimbursementRequest>  $reimbursementRequests  Their own reimbursement requests on the session, oldest first, as listPersonReimbursementRequests filtered by the session answers them, at most 25, which a teaching card shows (PAY-78, POR-12). Given by the read of the session alone, to a person who may read their own requests with a token whose scopes reach them, and left out of a list's rows and for any other caller.
     */
    public function __construct(
        public ?Registration $registration,
        public bool $mayRegister,
        public ?SessionMissing $missing,
        public array $toSign,
        public bool $paymentUnderWay,
        public ?WaitlistEntry $waitlistEntry,
        public bool $mayTakeAttendance,
        public bool $maySubmitAttendance,
        public bool $mayMoveOrCancel,
        #[Derived] public bool $mayMessage = false,
        #[Derived] public bool $maySetLinks = false,
        #[MayBeLeftOut] public ?array $others = null,
        #[MayBeLeftOut] public ?array $reimbursementRequests = null,
    ) {}

    /**
     * What the session is to the caller, with their own reimbursement requests on it.
     *
     * @param  ?list<ReimbursementRequest>  $requests  The requests; null where the caller may not read them.
     */
    public function withReimbursementRequests(?array $requests): self
    {
        return clone ($this, ['reimbursementRequests' => $requests]);
    }
}
