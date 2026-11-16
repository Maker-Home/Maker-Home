<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\PublicId;

/**
 * One person on the list of who is registered for an event, as an admin reads it (docs/design.md ADM-1,
 * EVT-12): the registration, the person, where it stands and whether they are current in the waiver the
 * event asks, and how many guests they bring. A person the caller may not see is left out of the list.
 */
final readonly class Registrant
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  PersonSummary  $person  Who is registered.
     * @param  RegistrationState  $state  Where it stands.
     * @param  ?bool  $waiverCurrent  Whether they are current in the waiver now; null for an event that asks none.
     * @param  \DateTimeInterface  $createdAt  When they were registered.
     * @param  int  $guestCount  How many guests they bring, each taking a seat and none named.
     */
    public function __construct(
        public PublicId $id,
        public PersonSummary $person,
        public RegistrationState $state,
        public ?bool $waiverCurrent,
        public \DateTimeInterface $createdAt,
        public int $guestCount,
    ) {}
}
