<?php

declare(strict_types=1);

namespace App\Contracts\Events;

use App\Support\Events\EventCategoryDetails;

/**
 * How another part reads one of the organization's categories of event (docs/design.md EVT-29): by its
 * public id, or by the row keys an event holds. Both answer a retired category too, since an event that
 * names one keeps it.
 */
interface EventCategoryRepository
{
    /**
     * The category a public id names, retired or not.
     *
     * @param  string  $eventCategoryId  The category's public id.
     * @return ?EventCategoryDetails The category, with `retired` true where it is retired, or null where the id names no category.
     */
    public function find(string $eventCategoryId): ?EventCategoryDetails;

    /**
     * The categories that row keys name, retired ones included. A key that names no category is not among
     * them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, EventCategoryDetails> Each category by its row key.
     */
    public function getByKeys(array $keys): array;
}
