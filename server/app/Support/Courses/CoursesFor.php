<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Contracts\Permissions\AudienceRecord;
use App\Enums\Events\EventAudience;
use App\Support\Events\EventsForMembers;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * The courses offered for one audience, as the permission function is asked about them (docs/design.md
 * EVT-17, EVT-2): every course for that audience has this one, so a list asks once for each audience
 * whether the caller reaches its courses through `audience`, as a course read by its id is asked. A
 * course for members is for the set the events for members are for ({@see EventsForMembers}), so who is
 * a member for a course is the one rule that says it for an event.
 */
final readonly class CoursesFor implements AudienceRecord
{
    /**
     * @param  EventAudience  $audience  Who the courses are for.
     */
    public function __construct(public EventAudience $audience) {}

    /**
     * The people the courses are for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return match ($this->audience) {
            EventAudience::Everyone => null,
            EventAudience::Members => (new EventsForMembers)->audience(),
        };
    }
}
