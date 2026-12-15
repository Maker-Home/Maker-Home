<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Support\Sessions\CategoryDetails;

/**
 * How another part reads one of the organization's categories of session (docs/design.md EVT-29): by its
 * public id, or by the row keys a session holds. Both answer a retired category too, since a session that
 * names one keeps it.
 */
interface CategoryRepository
{
    /**
     * The category a public id names, retired or not.
     *
     * @param  string  $categoryId  The category's public id.
     * @return ?CategoryDetails The category, with `retired` true where it is retired, or null where the id names no category.
     */
    public function find(string $categoryId): ?CategoryDetails;

    /**
     * The categories that row keys name, retired ones included. A key that names no category is not among
     * them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CategoryDetails> Each category by its row key.
     */
    public function getByKeys(array $keys): array;
}
