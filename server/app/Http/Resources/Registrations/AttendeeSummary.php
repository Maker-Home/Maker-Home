<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\ReachedPersonAnswer;
use App\Enums\PersonReachType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RosterReach;
use App\Support\Api\ReachedPerson;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person on a class's roster (docs/design.md EVT-9, EVT-11): their id and their name, and nothing else
 * of them. What it holds is decided by the roster, not by the caller's relationship to the person: an
 * instructor of the class is given each person registered by name, to take its attendance, and an admin
 * only those whose names they may see (R129). So an answer kept for a repeat that holds it is served
 * again only while the roster still gives the caller that person ({@see RosterReach::stillGives()}).
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class AttendeeSummary implements ReachedPersonAnswer
{
    /**
     * @param  PublicId  $id  The person's id.
     * @param  string  $name  Their display name.
     * @param  PublicId  $registrationId  The registration of the roster that names them, never written in the answer.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        private PublicId $registrationId,
    ) {}

    /**
     * The answer for a person registered.
     *
     * @param  Person  $person  The person.
     * @param  Registration  $registration  Their registration, whose roster names them.
     */
    public static function of(Person $person, Registration $registration): self
    {
        return new self($person->publicId(), $person->display_name, $registration->publicId());
    }

    /**
     * The person, named by the roster of the registration's class.
     */
    #[\Override]
    public function reachedPerson(): ReachedPerson
    {
        return new ReachedPerson($this->id, PersonReachType::Roster, $this->registrationId->value);
    }
}
