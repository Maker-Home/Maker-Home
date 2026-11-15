<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\EventGround\RegistrationState;
use App\Support\PublicId;

/**
 * What an event is to the signed-in caller (docs/design.md EVT-3, EVT-12, POR-8), as the registrations
 * part answers it: the registration they hold that is not canceled, with where it stands, or else whether
 * they may register now and, where not, what is missing.
 */
final readonly class CalendarYours
{
    /**
     * @param  ?PublicId  $registrationId  Their registration that is not canceled; null for none.
     * @param  ?RegistrationState  $registrationState  Where it stands: awaiting payment or confirmed; null for none.
     * @param  bool  $mayRegister  Whether registering for themselves now would pass every check before the payment.
     * @param  ?CalendarMissing  $missing  What keeps them from registering now; null where they may, or are registered.
     */
    public function __construct(
        public ?PublicId $registrationId,
        public ?RegistrationState $registrationState,
        public bool $mayRegister,
        public ?CalendarMissing $missing,
    ) {}
}
