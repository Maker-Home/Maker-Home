<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record of one person that another person made for them and paid for (docs/design.md PRM-15, EVT-3,
 * EVT-7): a registration for a session that a person registered someone else for, as a person and not as an
 * admin. The permission function gives whoever made it the relationship `registrar` to the record itself,
 * whether or not they are related to its person now, and nothing of the person it belongs to.
 */
interface RecordRegisteredByPerson extends RecordOfPerson
{
    /**
     * The row key of the person who made it for its person, as a person and not as an admin: a key the
     * server keeps, never one that leaves it; null where its person made it themselves, or an admin or a
     * key did.
     */
    public function registrarKey(): ?int;
}
