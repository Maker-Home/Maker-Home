<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Registrations` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Registrations
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'acceptWaitlistOffer',
        'acknowledgeNoShow',
        'cancelEventPurchase',
        'cancelEventRegistration',
        'changeEventCheckIn',
        'checkInRegistration',
        'clearRegistrationCompletion',
        'clearRegistrationNoShow',
        'confirmRegistrationAddress',
        'createEventWalkInCode',
        'createPersonSignatureRequest',
        'createSignatureRequest',
        'joinEventWaitlist',
        'leaveEventWaitlist',
        'markRegistrationNoShow',
        'registerForEvent',
        'registerPersonForEvent',
        'reissueRegistrationPass',
        'removeEventCheckIn',
        'setRegistrationCompletion',
        'signSignatureRequestAgreement',
        'startEventPurchase',
        'submitEventAttendance',
    ];
}
