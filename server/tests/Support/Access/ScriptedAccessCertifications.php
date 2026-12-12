<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessCertifications;
use App\Enums\Certifications\CertificationState;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\PlaceCertifications;

/**
 * Certifications for a unit test of the decider: what any place asks for, and where the person's holdings
 * stand, are what the test said, nothing unless it says; each question is kept.
 */
final class ScriptedAccessCertifications implements AccessCertifications
{
    /** What every place asks for. */
    public PlaceCertifications $asked;

    /** @var array<int, CertificationState> Where each holding stands, by the certification's row key. */
    public array $standings = [];

    /** @var list<string> Each question asked, by its method's name, in order. */
    public array $questions = [];

    /**
     * Nothing asked for, nothing held.
     */
    public function __construct()
    {
        $this->asked = new PlaceCertifications([], []);
    }

    /**
     * What a place asks for: what the test said, wherever.
     *
     * @param  Tool|Area  $place  The place.
     */
    #[\Override]
    public function listRequiredAt(Tool|Area $place): PlaceCertifications
    {
        $this->questions[] = 'askedAt';

        return $this->asked;
    }

    /**
     * What each place asks for: what the test said, for every one.
     *
     * @param  list<Tool|Area>  $places  The places.
     * @return list<PlaceCertifications>
     */
    #[\Override]
    public function listRequiredByPlace(array $places): array
    {
        $this->questions[] = 'askedAtEach';

        return array_map(fn (Tool|Area $place): PlaceCertifications => $this->asked, $places);
    }

    /**
     * Where the holdings stand: what the test said, of the certifications asked about.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, CertificationState>
     */
    #[\Override]
    public function getStatuses(Person $person, array $certificationKeys, \DateTimeImmutable $at): array
    {
        $this->questions[] = 'standingsOf';

        return array_intersect_key($this->standings, array_flip($certificationKeys));
    }

    /**
     * Where each person's holdings stand: what the test said, the same for every person.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, CertificationState>>
     */
    #[\Override]
    public function getStatusesByPerson(array $people, array $certificationKeys, \DateTimeImmutable $at): array
    {
        $this->questions[] = 'standingsOfEach';
        $standings = array_intersect_key($this->standings, array_flip($certificationKeys));
        $each = [];
        foreach ($people as $person) {
            $each[$person->id] = $standings;
        }

        return $each;
    }
}
