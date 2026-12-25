<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * A confirmed registration for a session whose person's name matches what was typed at a check-in
 * (EVT-9, HW-11): the registration, by a reference whose id checks the person in as a tap on the name
 * does and whose name is the person's, shortened. Nothing else of the person.
 */
final readonly class RegistrationMatch
{
    /**
     * @param  Reference  $registration  The registration: its id, and the person's display name shortened to what a screen shows.
     */
    public function __construct(
        #[References('registration')] public Reference $registration,
    ) {}
}
