<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A record that is for a set of people (docs/design.md CNT-1, CNT-2, EVT-17): a page, whose audience is
 * members in good standing or the holders of a role, or a program, which is for members or for every
 * person signed in. The permission function answers the relationship `audience` for a caller in the set,
 * and a caller outside it is refused with the audience the record is for. A record for every person
 * signed in names no set: every caller with a person is in it.
 */
interface AudienceRecord
{
    /**
     * The set of people the record is for; null where it is for every person signed in.
     */
    public function audience(): ?PeopleSetChoice;
}
