<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonRepository;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\People\MaskedEmail;

/**
 * Where a link to sign what a session asks would go, as the instructor's card shows it (docs/design.md AGR-6,
 * AGR-8, EVT-11): the address a person's own messages go to, in part, and whether a person under 18 has a
 * parent or guardian on record with an address, who is sent the link as well. Worked out from the record
 * each time, never stored.
 */
final readonly class EmailHints
{
    /**
     * @param  PersonRepository  $people  The address each person's messages go to.
     * @param  Minors  $minors  Whether a person is under 18, as the one place that decides it says.
     * @param  GuardianshipRepository  $guardianships  The parents and guardians on record of a person under 18.
     */
    public function __construct(
        private PersonRepository $people,
        private Minors $minors,
        private GuardianshipRepository $guardianships,
    ) {}

    /**
     * The address each of some people's messages go to, in part, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, string> By the people's row keys; a person with no address is not there.
     */
    public function hintsOf(array $people): array
    {
        if ($people === []) {
            return [];
        }

        return array_map(static fn (ContactPoint $point): string => MaskedEmail::of($point->value), $this->people->getEmailsByPerson($people));
    }

    /**
     * Which of some people are under 18 with a parent or guardian on record who has an address.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the people's row keys.
     */
    public function guardianOnRecord(array $people): array
    {
        $guardians = [];
        $of = [];
        foreach ($people as $person) {
            if ($this->minors->isUnder18($person)) {
                $of[$person->id] = $this->guardianships->getGuardians($person);
                array_push($guardians, ...$of[$person->id]);
            }
        }
        if ($guardians === []) {
            return [];
        }
        $reachable = $this->people->getEmailsByPerson($guardians);
        $with = [];
        foreach ($of as $personKey => $theirs) {
            foreach ($theirs as $guardian) {
                if (isset($reachable[$guardian->id])) {
                    $with[$personKey] = true;
                }
            }
        }

        return $with;
    }
}
