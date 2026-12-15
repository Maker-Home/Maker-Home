<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Contracts\Sessions\RegistrationDetails;
use App\Http\Resources\Registrations\Registration;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Support\Refusal;

/**
 * What one session is to one person ({@see RegistrationDetails}): the registration they hold for it that was
 * not canceled, if any, as its own read gives it to them (docs/design.md EVT-3, API-26), which says where it
 * stands, whether they may cancel it themselves now (EVT-7) and until when a cancel gives back everything (EVT-8),
 * what it rests on and what rests on it (CERT-5), and where it is a no-show, where it stands on the no-show
 * policy's ladder and for an appeal (EVT-21, EVT-22); and whether they may register for it now. Where they may
 * not, the refusal is what registering would answer now, its message the server's words of what is missing and
 * how to get it. Apart from both, what the session asks that they have still to sign, which holds no registration
 * back (R574, CNT-7): each named before they register and after, until they sign it. And whether a purchase of
 * seats they bought there is being paid, which keeps them from registering until it settles.
 */
final readonly class RegistrationDetail
{
    /**
     * @param  ?Registration  $registration  The registration they hold that was not canceled, as its read gives it to them; null for none.
     * @param  bool  $mayRegister  Whether registering now would pass every check before the payment.
     * @param  ?Refusal  $whyNot  What registering would answer now where they may not; null where they may, or hold a registration.
     * @param  list<array{documentId: string, versionNumber: int, title: string}>  $toSign  Each document that must be signed that the session asks and they have still to sign, in the session's order, by its id, the number of its current version, the one signed, and that version's title; empty for none.
     * @param  bool  $paymentUnderWay  Whether a purchase of seats they bought for the session is open with its charge not settled.
     * @param  ?WaitlistEntry  $waitlistEntry  Their place on the session's waitlist that has not ended; null for none.
     *
     * @throws \InvalidArgumentException When the facts disagree.
     */
    public function __construct(
        public ?Registration $registration,
        public bool $mayRegister,
        public ?Refusal $whyNot,
        public array $toSign = [],
        public bool $paymentUnderWay = false,
        public ?WaitlistEntry $waitlistEntry = null,
    ) {
        if ($mayRegister && ($registration !== null || $whyNot !== null)) {
            throw new \InvalidArgumentException('A person who may register holds no registration and is refused nothing.');
        }
    }
}
