<?php

declare(strict_types=1);

namespace App\Enums\Courses;

/**
 * The orders a list of courses can be asked for in (docs/design.md ADM-1, API-5): by name, or by when its
 * last class started, a leading minus from last to first. A course never offered stands as the oldest:
 * first from first to last, last from last to first. Courses alike in the order come by their row, in the
 * same direction, so the order is total.
 */
enum CourseSort: string
{
    /** By name, A to Z. */
    case Name = 'name';

    /** By name, Z to A. */
    case NameDescending = '-name';

    /** By when its last class started, the oldest first. */
    case LastClass = 'lastClass';

    /** By when its last class started, the newest first. */
    case LastClassDescending = '-lastClass';

    /**
     * The columns the list is ordered by, the order's own and then the row. Last to first names them by
     * their table and first to last does not, so the cursor of one order lacks the columns of the other,
     * and the pager refuses it there as a cursor another list gave.
     *
     * @return array{string, string}
     */
    public function columns(): array
    {
        return match ($this) {
            self::Name => ['name', 'id'],
            self::NameDescending => ['courses.name', 'courses.id'],
            self::LastClass => ['last_class_order', 'id'],
            self::LastClassDescending => ['courses.last_class_order', 'courses.id'],
        };
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return $this === self::NameDescending || $this === self::LastClassDescending;
    }

    /**
     * Whether it orders by the last class, which the list's query joins in for it alone.
     */
    public function byLastClass(): bool
    {
        return $this === self::LastClass || $this === self::LastClassDescending;
    }
}
