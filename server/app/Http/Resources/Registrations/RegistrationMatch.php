<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\PublicId;

/**
 * A confirmed registration for a session whose person's name matches what was typed at a check-in
 * (docs/design.md EVT-9, HW-11): the registration's id, which checks the person in as a tap on the name
 * does, and the person's name, shortened. Nothing else of the person.
 */
final readonly class RegistrationMatch
{
    /**
     * @param  PublicId  $registrationId  The registration's id.
     * @param  string  $name  The person's display name, shortened to what a screen shows.
     */
    public function __construct(
        public PublicId $registrationId,
        public string $name,
    ) {}
}
