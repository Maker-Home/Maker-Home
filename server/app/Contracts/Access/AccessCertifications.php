<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Enums\Certifications\CertificationState;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\PlaceCertifications;

/**
 * What the access decision reads of certifications (docs/design.md CERT-2, CERT-6, ACC-2 step 7, P5, P6):
 * what a place asks for, and where a person's holdings of some certifications stand at a moment. It
 * answers facts as they stand, each in a fixed number of statements, and decides nothing: whether they
 * let anyone in is {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessCertifications
{
    /**
     * What a place asks for.
     *
     * @param  Tool|Area  $place  The tool or the area.
     */
    public function listRequiredAt(Tool|Area $place): PlaceCertifications;

    /**
     * What each of some places asks for, as {@see listRequiredAt()} answers for one, in the same reads for them
     * all.
     *
     * @param  list<Tool|Area>  $places  The tools and the areas.
     * @return list<PlaceCertifications> One for each place, in the order given.
     */
    public function listRequiredByPlace(array $places): array;

    /**
     * Where a person's holdings of some certifications stand on the organization's day of a moment, each
     * as the one place that works it out says. A certification the person holds no holding of that is not
     * revoked is left out.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, CertificationState> By the certification's row key.
     */
    public function getStatuses(Person $person, array $certificationKeys, \DateTimeImmutable $at): array;

    /**
     * Where each of some people's holdings of some certifications stand on the organization's day of a
     * moment, as {@see getStatuses()} answers for one, in the same reads for them all.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, CertificationState>> By the person's row key, then the certification's; a person who holds none is left out.
     */
    public function getStatusesByPerson(array $people, array $certificationKeys, \DateTimeImmutable $at): array;
}
