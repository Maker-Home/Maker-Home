<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * The orders a list of a person's registrations can be asked for in (docs/design.md API-5, ADM-2): by
 * when each was made, a leading minus from last to first. Registrations made at one moment come by their
 * row, in the same direction, so the order is total.
 */
enum RegistrationSort: string
{
    /** By when it was made, first to last. */
    case CreatedAt = 'createdAt';

    /** By when it was made, last to first. */
    case CreatedAtDescending = '-createdAt';

    /**
     * The columns the list is ordered by, the moment and then the row. Last to first names them by their
     * table and first to last does not, so the cursor of one order lacks the columns of the other, and the
     * pager refuses it there as a cursor another list gave.
     *
     * @return array{string, string}
     */
    public function columns(): array
    {
        return $this->isDescending() ? ['event_registrations.created_at', 'event_registrations.id'] : ['created_at', 'id'];
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return $this === self::CreatedAtDescending;
    }
}
