<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Support\EventGround\EventCategoryFacts;

/**
 * How another part reads one of the organization's categories of event (docs/design.md EVT-29): by its
 * public id, or by the row keys an event holds. Both answer a retired category too, since an event that
 * names one keeps it.
 */
interface EventCategoryBook
{
    /**
     * The category a public id names, retired or not.
     *
     * @param  string  $eventCategoryId  The category's public id.
     * @return ?EventCategoryFacts The category, with `retired` true where it is retired, or null where the id names no category.
     */
    public function find(string $eventCategoryId): ?EventCategoryFacts;

    /**
     * The categories that row keys name, retired ones included. A key that names no category is not among
     * them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, EventCategoryFacts> Each category by its row key.
     */
    public function byKeys(array $keys): array;
}
