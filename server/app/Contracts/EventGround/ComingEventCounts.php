<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

/**
 * How many coming events name each of some categories (docs/design.md EVT-29, EVT-2), as the events part
 * answers it to the categories part: the events every caller sees whole on the calendar, published, not
 * private, not canceled, for everyone, with a meeting not yet over, a class counted under its course's
 * categories. So every caller is answered the same. Worked out when asked, never stored.
 */
interface ComingEventCounts
{
    /**
     * The counts of some categories.
     *
     * @param  list<int>  $categoryKeys  The categories' row keys.
     * @return array<int, int> By the categories' row keys, every key given among them, zero where no coming event names it.
     */
    public function byCategory(array $categoryKeys): array;
}
