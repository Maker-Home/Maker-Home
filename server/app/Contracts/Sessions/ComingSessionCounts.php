<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

/**
 * How many coming events name each of some categories (docs/design.md EVT-29, EVT-2), as the events part
 * answers it to the categories part: the events every caller sees whole on the calendar, published, not
 * private, not canceled, for everyone, not yet over, a class counted under its program's
 * categories. So every caller is answered the same. Worked out when asked, never stored.
 */
interface ComingSessionCounts
{
    /**
     * The counts of some categories.
     *
     * @param  list<int>  $categoryKeys  The categories' row keys.
     * @return array<int, int> By the categories' row keys, every key given among them, zero where no coming session names it.
     */
    public function countByCategory(array $categoryKeys): array;
}
