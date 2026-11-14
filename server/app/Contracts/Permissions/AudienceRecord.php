<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A record that is for a set of people (docs/design.md CNT-1, CNT-2): a page, whose audience is members
 * in good standing or the holders of a role. The permission function answers the relationship `audience`
 * for a caller in the set, and a caller outside it is refused with the audience the record is for.
 */
interface AudienceRecord
{
    /**
     * The set of people the record is for.
     */
    public function audience(): PeopleSetChoice;
}
