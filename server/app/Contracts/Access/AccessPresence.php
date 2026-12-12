<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\Presence;

/**
 * Who is present at a place (docs/design.md HW-10, AGE-5, EVT-34, ACC-13, P6): the one function that says
 * so, read from the access record and never stored. Whether a guardian is present, whether an instructor
 * has badged in and who is in the building are each asked of it, and of nothing else.
 */
interface AccessPresence
{
    /**
     * Which of some people were present at a tool or an area within a number of seconds up to a moment, in
     * one statement. Present at an area is an allowed check at that area, or at an area or a tool inside it,
     * however deep; present at a tool is an allowed check at that tool. A refused check never counts, nor
     * one after the moment, nor one more than the seconds before it.
     *
     * @param  list<Person>  $people  The people asked about, saved.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<Person> Those of the people who were present, in the order given.
     */
    public function listPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array;

    /**
     * The last moment each of some people was present at a tool or an area within a number of seconds up to
     * a moment, present as {@see listPresent()} says it, in one statement: so one read answers, for several
     * spans that end at the moment, whether each person was present inside each.
     *
     * @param  list<Person>  $people  The people asked about, saved.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, \DateTimeImmutable> By the person's row key; one not present is left out.
     */
    public function listLastPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array;

    /**
     * Everyone present at an area within a number of seconds up to a moment, each once, with the moment of
     * their last such check, in one statement: present as {@see listPresent()} says it, of anyone.
     *
     * @param  Area  $area  The area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<Presence> In the order of the people's row keys.
     */
    public function listEveryonePresent(Area $area, int $seconds, \DateTimeImmutable $at): array;
}
