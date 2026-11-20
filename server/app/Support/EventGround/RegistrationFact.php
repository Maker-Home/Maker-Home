<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Contracts\EventGround\RegistrationFacts;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Registrations\HeldUpRegistration;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Http\Resources\Registrations\RegistrationRestsOn;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Support\Refusal;

/**
 * What one event is to one person ({@see RegistrationFacts}): the registration they hold for it that was
 * not canceled, if any, and whether they may register for it now. Where they may not, the refusal is what
 * registering would answer now, its message the server's words of what is missing and how to get it. Apart
 * from both, the agreement the event asks that they have still to sign, which holds no registration back
 * (docs/design.md R574): named before they register and after, until they sign it. Where they hold a
 * registration, whether they may cancel it themselves now, by the event's terms (EVT-7), and until when a
 * cancel of it gives back everything, by the terms that hold for it (EVT-8). And whether a
 * purchase of seats they bought there is being paid, which keeps them from registering until it settles.
 * And, for a registration held, what it rests on and what rests on it (CERT-5), and where it is a no-show,
 * where it stands on the no-show policy's ladder and for an appeal (EVT-21, EVT-22).
 */
final readonly class RegistrationFact
{
    /**
     * @param  ?string  $registrationId  The public id of the registration they hold that was not canceled; null for none.
     * @param  ?RegistrationState  $state  Where that registration stands; null for none.
     * @param  bool  $mayRegister  Whether registering now would pass every check before the payment.
     * @param  ?Refusal  $whyNot  What registering would answer now where they may not; null where they may, or hold a registration.
     * @param  ?string  $documentId  The id of the document that must be signed, the agreement the event asks, that they have still to sign; null for none.
     * @param  ?int  $agreementVersionNumber  The number of that agreement's current version, which is the one signed; null for none.
     * @param  bool  $mayCancel  Whether they may cancel the registration they hold themselves now; false where they hold none.
     * @param  bool  $paymentUnderWay  Whether a purchase of seats they bought for the event is open with its charge not settled.
     * @param  ?WaitlistEntry  $waitlistEntry  Their place on the event's waitlist that has not ended; null for none.
     * @param  list<RegistrationRestsOn>  $restsOn  What the registration they hold rests on; empty where it rests on nothing or they hold none.
     * @param  list<HeldUpRegistration>  $heldUp  Their later registrations that rest on the one they hold; empty where none does or they hold none.
     * @param  ?\DateTimeImmutable  $fullRefundUntil  Until when, inclusive, a cancel of the registration they hold gives back everything; null where they hold none, or the event has no meeting yet.
     * @param  ?RegistrationNoShow  $noShow  The registration they hold as a no-show, as its own read answers it; null where they hold none or it is no no-show.
     *
     * @throws \InvalidArgumentException When a registration is given without its state, or the facts disagree.
     */
    public function __construct(
        public ?string $registrationId,
        public ?RegistrationState $state,
        public bool $mayRegister,
        public ?Refusal $whyNot,
        public ?string $documentId = null,
        public ?int $agreementVersionNumber = null,
        public bool $mayCancel = false,
        public bool $paymentUnderWay = false,
        public ?WaitlistEntry $waitlistEntry = null,
        public array $restsOn = [],
        public array $heldUp = [],
        public ?\DateTimeImmutable $fullRefundUntil = null,
        public ?RegistrationNoShow $noShow = null,
    ) {
        if (($registrationId === null) !== ($state === null)) {
            throw new \InvalidArgumentException('A registration is given with its state, and only then.');
        }
        if ($mayRegister && ($registrationId !== null || $whyNot !== null)) {
            throw new \InvalidArgumentException('A person who may register holds no registration and is refused nothing.');
        }
        if ($mayCancel && $registrationId === null) {
            throw new \InvalidArgumentException('Only a registration held may be canceled.');
        }
        if ($registrationId === null && ($restsOn !== [] || $heldUp !== [] || $fullRefundUntil !== null || $noShow !== null)) {
            throw new \InvalidArgumentException('Only a registration held rests on another, has another rest on it, has a full refund, or is a no-show.');
        }
        if (($documentId === null) !== ($agreementVersionNumber === null)) {
            throw new \InvalidArgumentException('An agreement to sign is named with its version.');
        }
    }
}
