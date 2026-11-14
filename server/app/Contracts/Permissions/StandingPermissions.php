<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;

/**
 * Which permissions a person holds now by their standing alone (docs/design.md DIR-2, PRM-8, PRM-11): the
 * permission function's own answer, so a list of what a person may do carries them beside what roles give,
 * and a screen that decides from that list offers them.
 */
interface StandingPermissions
{
    /**
     * The permissions marked as held in good standing that the person holds now, being in good standing
     * or in grace, in the catalogue's order; none for a person whose standing is not.
     *
     * @param  Person  $person  The person.
     * @return list<Permission>
     */
    public function heldByStanding(Person $person): array;
}
