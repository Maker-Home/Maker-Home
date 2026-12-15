<?php

declare(strict_types=1);

namespace App\Enums\Programs;

/**
 * The orders a list of programs can be asked for in (docs/design.md ADM-1, API-5): by name, or by when its
 * last session started, a leading minus from last to first. A program never offered stands as the oldest:
 * first from first to last, last from last to first. Programs alike in the order come by their row, in the
 * same direction, so the order is total.
 */
enum ProgramSort: string
{
    /** By name, A to Z. */
    case Name = 'name';

    /** By name, Z to A. */
    case NameDescending = '-name';

    /** By when its last session started, the oldest first. */
    case LastSession = 'lastSession';

    /** By when its last session started, the newest first. */
    case LastSessionDescending = '-lastSession';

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
            self::NameDescending => ['programs.name', 'programs.id'],
            self::LastSession => ['last_class_order', 'id'],
            self::LastSessionDescending => ['programs.last_class_order', 'programs.id'],
        };
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return $this === self::NameDescending || $this === self::LastSessionDescending;
    }

    /**
     * Whether it orders by the last class, which the list's query joins in for it alone.
     */
    public function byLastSession(): bool
    {
        return $this === self::LastSession || $this === self::LastSessionDescending;
    }
}
