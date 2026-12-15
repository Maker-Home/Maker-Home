<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Support\Access\RegistrationAccess;
use App\Support\PublicId;

/**
 * What the access part reads of registrations for sessions (docs/design.md EVT-33 to EVT-37, P5): the
 * registration a session pass is for, a person's registrations whose window could hold a moment, and which
 * passes and registrations a session's access record names. A registration is read with its class's
 * access, start, end and areas, whether its address is proven, the people named to teach its class as
 * they stand at the read, and when one of them checked it in, so the decider can ask whether a place
 * that waits for an instructor has one. The registrations part implements it. It answers facts as they
 * stand and decides nothing: whether a registration lets anyone in is {@see AccessDecision}'s alone. It
 * writes nothing.
 */
interface AccessRegistrations
{
    /**
     * The registration a session pass is for, whatever state it is in, in a fixed number of statements.
     *
     * @param  int  $sessionPassKey  The pass's row key.
     * @return ?RegistrationAccess Null where no pass has that key.
     */
    public function findBySessionPass(int $sessionPassKey): ?RegistrationAccess;

    /**
     * A person's registrations that are confirmed and not canceled, of classes not canceled, whose
     * widest window could hold a moment, in a fixed number of statements.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RegistrationAccess> The oldest registration first.
     */
    public function listConfirmed(Person $person, \DateTimeImmutable $at): array;

    /**
     * The row keys of every session pass issued for a registration of a session, replaced ones among them.
     *
     * @param  int  $sessionKey  The session's row key.
     * @return list<int>
     */
    public function listSessionPassKeys(int $sessionKey): array;

    /**
     * The registration each of some session passes is for, by its id, in one read.
     *
     * @param  list<int>  $sessionPassKeys  The passes' row keys.
     * @return array<int, PublicId> By the pass's row key; a key of no pass is left out.
     */
    public function getRegistrationIdsBySessionPass(array $sessionPassKeys): array;
}
