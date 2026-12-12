<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;

/**
 * Making a person a system admin from the server itself (docs/design.md OPS-31, SEC-61): the first one,
 * a new one, or one to restore access, for the command line and for tests. No operation reaches it.
 */
interface SystemAdmins
{
    /**
     * Give the person a role that carries the global admin permission, with no end and given by nobody,
     * which the trail records as the command line's or the system's, as the actor set says. A person who
     * already holds such a role is given nothing more.
     *
     * The role is the first role still in use that carries the global admin permission; when none does,
     * the starting system admin role is made again.
     *
     * @param  Person  $person  The person, who stands.
     * @return RoleGrant The holding that makes them a system admin.
     */
    public function grant(Person $person): RoleGrant;
}
