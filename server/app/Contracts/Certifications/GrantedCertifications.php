<?php

declare(strict_types=1);

namespace App\Contracts\Certifications;

use App\Models\Certifications\Certification;
use App\Models\People\Person;

/**
 * What another part reads of the certifications a person holds (docs/design.md CERT-1, CERT-2, CERT-6,
 * SVC-11), as the certifications part answers it: which of a person's holdings count on a day, current or
 * due for renewal by the one condition the doors read, each with the last day it is valid as it stands;
 * and certifications by their ids. It answers facts as they stand, worked out each time and kept nowhere
 * else (P6), and writes nothing.
 */
interface GrantedCertifications
{
    /**
     * The certifications a person holds in a state that counts on a day, current or due for renewal, each
     * with the last day its holding is valid as it stands.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications asked about, by their row keys.
     * @param  string  $date  The day, `Y-m-d`.
     * @return array<int, ?string> By the certification's row key, the last day it is valid, `Y-m-d`; null
     *                             for one that never expires. One that does not count is left out.
     */
    public function listCounting(Person $person, array $certificationKeys, string $date): array;

    /**
     * The certifications not deleted among some public ids.
     *
     * @param  list<string>  $publicIds  The ids as they arrived.
     * @return array<string, Certification> By the public id; an id of none, or of one deleted, is left out.
     */
    public function listInUse(array $publicIds): array;

    /**
     * Some certifications by their row keys, deleted ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification> By the row key.
     */
    public function getByKeys(array $keys): array;
}
