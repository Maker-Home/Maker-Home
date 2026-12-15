<?php

declare(strict_types=1);

namespace App\Contracts\Certifications;

use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Certifications\ClassCertification;
use App\Support\Refusal;

/**
 * What a session's attendance asks of certifications (docs/design.md CERT-3, CERT-7, EVT-10), as the
 * certifications part answers it: which certifications a program grants and which it refreshes, their names,
 * and the grant to a person who completed a class, recorded with the class as its source; and, where a
 * person does not meet the requirements of a certification the class grants (CERT-15), whom the mark is
 * refused and whose completion holds up the attendance. The sessions and registrations parts reach
 * certifications through it alone.
 */
interface ClassCertifications
{
    /**
     * The certifications a program grants, not deleted, by name.
     *
     * @param  int  $programKey  The program's row key.
     * @return list<ClassCertification>
     */
    public function listGrantedByProgram(int $programKey): array;

    /**
     * The certifications whose refresher program a program is and that completing it renews, not deleted,
     * by name (CERT-7).
     *
     * @param  int  $programKey  The program's row key.
     * @return list<ClassCertification>
     */
    public function listRefreshedByProgram(int $programKey): array;

    /**
     * Some certifications by their row keys, deleted ones included, since a mark keeps what was earned.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ClassCertification> By row key.
     */
    public function getByKeys(array $keys): array;

    /**
     * Grant a certification to a person who completed a class, inside the caller's transaction: a first
     * grant, a renewal of one due for renewal or expired where the certification is renewed by retaking its
     * program (CERT-7), or a grant after a lapse, recorded with the class as its source and as granted by
     * completing a class.
     *
     * @param  Person  $person  Who completed it.
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $sessionKey  The session's row key.
     * @param  ActedBy  $by  Who submitted the attendance, or marked the completion after: a person or an integration key.
     * @return true|Refusal A refusal: `certificationHeld` for a person who holds it, current, before its
     *                      renewal opens; `renewalMethodNotAllowed` for a renewal of one not renewed
     *                      by its program; `notFound` for a certification deleted; `ownRecord` or
     *                      `permissionNotHeld` for one that carries permissions the one who submits or
     *                      marks may not grant (PRM-7).
     */
    public function grantForClass(Person $person, int $certificationKey, int $sessionKey, ActedBy $by): true|Refusal;

    /**
     * Renew a certification a person holds by its refresher program, inside the caller's transaction: only
     * where they hold it, due for renewal or expired, and it is renewed by its refresher program (CERT-7).
     *
     * @param  Person  $person  Who completed the refresher.
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $sessionKey  The session's row key.
     * @param  ActedBy  $by  Who submitted the attendance, or marked the completion after: a person or an integration key.
     * @return bool Whether it was renewed; false where there was nothing to renew: not held, held and
     *              current before renewal opens, lapsed, revoked, deleted, or not renewed by its refresher.
     */
    public function renewForClass(Person $person, int $certificationKey, int $sessionKey, ActedBy $by): bool;

    /**
     * The refusal of a mark of a person completed in a class whose program grants certifications whose
     * requirements the person does not meet (CERT-15, EVT-10), naming each with what is missing, as the
     * grant itself asks it, whatever the mark says was earned; null where they meet them all.
     *
     * @param  Person  $person  Who would be marked.
     * @param  list<int>  $certificationKeys  The row keys of the certifications the class's program grants.
     * @return ?Refusal A refusal with code `requirementsNotMet`.
     */
    public function checkRequirements(Person $person, array $certificationKeys): ?Refusal;

    /**
     * Of some people on the roster of a session of a program, those who do not meet a requirement of a
     * certification the program grants (CERT-15), as the grant asks it, in a fixed number of statements however
     * many are asked about.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those lacking a requirement, in the order given.
     */
    public function listLackingRequirements(int $programKey, array $personKeys): array;
}
