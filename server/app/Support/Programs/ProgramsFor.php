<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Contracts\Permissions\AudienceRecord;
use App\Enums\Sessions\ProgramAudience;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Sessions\SessionsForMembers;

/**
 * The programs offered for one audience, as the permission function is asked about them (docs/design.md
 * EVT-17, EVT-2): every program for that audience has this one, so a list asks once for each audience
 * whether the caller reaches its programs through `audience`, as a program read by its id is asked. A
 * program for members is for the set the sessions for members are for ({@see SessionsForMembers}), so who is
 * a member for a program is the one rule that says it for a session.
 */
final readonly class ProgramsFor implements AudienceRecord
{
    /**
     * @param  ProgramAudience  $audience  Who the programs are for.
     */
    public function __construct(public ProgramAudience $audience) {}

    /**
     * The people the programs are for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return match ($this->audience) {
            ProgramAudience::Everyone => null,
            ProgramAudience::Members => (new SessionsForMembers)->audience(),
        };
    }
}
