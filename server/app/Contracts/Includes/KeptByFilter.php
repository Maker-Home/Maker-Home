<?php

declare(strict_types=1);

namespace App\Contracts\Includes;

/**
 * A list include whose list is one of every record of its type (docs/design.md API-25, R577): its first page is the
 * list kept to the record read by some of the list's own filters, which the list goes on from with the same filters.
 * It names those filters, so the walk of the routes holds the list to declaring each.
 */
interface KeptByFilter
{
    /**
     * The list's filters the include applies to keep it to the record, by their names as the list's request takes
     * them.
     *
     * @return non-empty-list<string>
     */
    public function getListFilters(): array;
}
