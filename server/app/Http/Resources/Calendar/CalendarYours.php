<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Registrations\HeldUpRegistration;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Http\Resources\Registrations\RegistrationRestsOn;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * What an event is to the signed-in caller (docs/design.md EVT-3, EVT-12, POR-8), as the registrations
 * part answers it: the registration they hold that is not canceled, with where it stands, or else whether
 * they may register now and, where not, what is missing; and, either way, what the event asks that they
 * have still to sign; whether they may cancel the registration they hold themselves now, and until
 * when a cancel of it gives back everything, by the terms that hold for it (EVT-8); and
 * whether a payment for seats they bought there is going through; and whether they may take its attendance,
 * as an instructor of it or an admin, as the permission function answers it; and what the registration they
 * hold rests on and what rests on it, as its own read gives them (CERT-5); and whether a move or a cancel
 * they asked for as an instructor of it would be made at once, nobody being signed up (EVT-11); and, where the
 * registration they hold is a no-show, where it stands and its appeal, as the registration's own read answers
 * it (EVT-21, EVT-22); and whether they may send the people registered a message now (EVT-11).
 */
final readonly class CalendarYours
{
    /**
     * @param  ?PublicId  $registrationId  Their registration that is not canceled; null for none.
     * @param  ?RegistrationState  $registrationState  Where it stands: awaiting payment or confirmed; null for none.
     * @param  bool  $mayRegister  Whether registering for themselves now would pass every check before the payment.
     * @param  ?CalendarMissing  $missing  What keeps them from registering now; null where they may, or are registered.
     * @param  list<CalendarToSign>  $toSign  What the event asks the caller to sign that they have not: the waiver where it asks it, then each agreement its course asks, each by its document, its current version and that version's title. Empty where nothing is left to sign.
     * @param  bool  $mayCancel  Whether canceling their registration themselves now would be accepted by the event's terms: until its first meeting starts; false where they hold none.
     * @param  ?\DateTimeInterface  $fullRefundUntil  Until when a cancel of their registration gives back everything: the event's deadline, or its start where the event moved after their seat was taken; null where they hold none, or the event has no meeting yet.
     * @param  bool  $paymentUnderWay  Whether a purchase of seats at this event that they started has a charge not settled; while it has, they may not register.
     * @param  ?WaitlistEntry  $waitlistEntry  Their place on the event's waitlist that has not ended; null for none.
     * @param  bool  $mayTakeAttendance  Whether they may take its attendance now: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that takes every event's.
     * @param  list<RegistrationRestsOn>  $restsOn  For each certification the class requires that they do not hold yet and have on its way, the earlier registration of theirs that gives it; empty where it rests on nothing or they hold none.
     * @param  list<HeldUpRegistration>  $heldUp  Their later registrations that rest on the one they hold, down the chain, which a cancel of it cancels too; empty where none does or they hold none.
     * @param  bool  $mayMoveOrCancel  Whether any move or a cancel of it that they asked for now would be made at once: they may ask for one, as one of its instructors, nobody is signed up for it and no meeting of it has started. False where somebody is signed up, so any request would wait for an admin; where a meeting has started, so a cancel, or a move of its area or of a meeting that has started, would wait for an admin, while a move of the meetings still to come alone is made at once; and where they may make none.
     * @param  ?RegistrationNoShow  $noShow  The registration they hold as a no-show, the same record and under the same visibility as the registration's own read gives its `noShow`: its standing, when it was acknowledged and excused, until when it may be appealed and the appeal on file. Null where they hold none, or it is no no-show.
     * @param  bool  $mayMessage  Whether they may send the people registered for it a message now, as the permission function answers it for this event: as one of its instructors while their reach over the class lasts, with their roles' powers live and a token that carries their roles, or by a role that messages every event's; false for a canceled event. Worked out at the moment of the answer.
     */
    public function __construct(
        public ?PublicId $registrationId,
        public ?RegistrationState $registrationState,
        public bool $mayRegister,
        public ?CalendarMissing $missing,
        public array $toSign,
        public bool $mayCancel,
        public ?\DateTimeInterface $fullRefundUntil,
        public bool $paymentUnderWay,
        public ?WaitlistEntry $waitlistEntry,
        public bool $mayTakeAttendance,
        public array $restsOn,
        public array $heldUp,
        public bool $mayMoveOrCancel,
        public ?RegistrationNoShow $noShow = null,
        #[Derived] public bool $mayMessage = false,
    ) {}
}
