<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Support\Access\RegistrationAccess;
use App\Support\PublicId;

/**
 * What the access part reads of registrations for events (docs/design.md EVT-33 to EVT-37, P5): the
 * registration a class pass is for, a person's registrations whose window could hold a moment, and which
 * passes and registrations an event's access record names. A registration is read with its class's
 * access and meetings, whether its address is proven, the people named to teach its class as they stand
 * at the read, and when one of them checked it in at each meeting, so the decider can ask whether a place
 * that waits for an instructor has one. The registrations part implements it. It answers facts as they
 * stand and decides nothing: whether a registration lets anyone in is {@see AccessDecision}'s alone. It
 * writes nothing.
 */
interface AccessRegistrations
{
    /**
     * The registration a class pass is for, whatever state it is in, in a fixed number of statements.
     *
     * @param  int  $classPassKey  The pass's row key.
     * @return ?RegistrationAccess Null where no pass has that key.
     */
    public function findByClassPass(int $classPassKey): ?RegistrationAccess;

    /**
     * A person's registrations that are confirmed and not canceled, of classes not canceled, with a
     * meeting whose widest window could hold a moment, in a fixed number of statements.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RegistrationAccess> The oldest registration first.
     */
    public function listConfirmed(Person $person, \DateTimeImmutable $at): array;

    /**
     * The row keys of every class pass issued for a registration of an event, replaced ones among them.
     *
     * @param  int  $eventKey  The event's row key.
     * @return list<int>
     */
    public function listClassPassKeys(int $eventKey): array;

    /**
     * The registration each of some class passes is for, by its id, in one read.
     *
     * @param  list<int>  $classPassKeys  The passes' row keys.
     * @return array<int, PublicId> By the pass's row key; a key of no pass is left out.
     */
    public function getRegistrationIdsByClassPass(array $classPassKeys): array;
}
