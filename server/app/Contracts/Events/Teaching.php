<?php

declare(strict_types=1);

namespace App\Contracts\Events;

use App\Models\People\Person;

/**
 * Whether a person teaches (docs/design.md POR-12, EVT-11, PRM-15), as the events part answers it: for the
 * read of who is calling, so the member's menu offers Teaching without a call of its own, and for the
 * permission function's relationship `instructor`. Worked out when asked, and stored nowhere.
 */
interface Teaching
{
    /**
     * Whether the person is an instructor of a class that is coming up or under way, or whose attendance
     * is not submitted: published, not canceled, and with a meeting that has not ended, or whose last
     * meeting ended a short while ago.
     *
     * @param  Person  $person  The person.
     */
    public function teaches(Person $person): bool;

    /**
     * Whether a person teaches one event now, as its row says: the question of the relationship
     * `instructor`, asked each time so a person taken off it teaches it no more at once.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $eventKey  The event's row key.
     */
    public function teachesEvent(int $personKey, int $eventKey): bool;

    /**
     * Which of some events a person teaches now, by the rule {@see self::teachesEvent()} asks of one,
     * found once for all of them: the question of a list that shows on each event whether its instructor
     * may act on it.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int> The row keys of those they teach.
     */
    public function taughtOf(int $personKey, array $eventKeys): array;
}
