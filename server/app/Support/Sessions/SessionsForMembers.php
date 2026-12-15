<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Contracts\Permissions\AudienceRecord;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * The sessions for members, as the permission function is asked about them (docs/design.md EVT-2, PRM-11;
 * decisions 12 and 13 of the plan): a record for the set of members as sessions count them, which a
 * caller in the set reaches through `audience` by the key `events.session.mine.view`, and any other caller is
 * refused with that set named. Every session for members has this one audience, so one ask a call answers
 * for all of them.
 */
final readonly class SessionsForMembers implements AudienceRecord
{
    /**
     * The members as sessions count them: everyone in good standing or in grace, and anyone pending only
     * because their paid first term waits for a program (EVT-1, MEM-24).
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return new PeopleSetChoice(PeopleSetKey::SessionMembers);
    }
}
