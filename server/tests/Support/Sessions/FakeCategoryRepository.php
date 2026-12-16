<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Contracts\Sessions\CategoryRepository;
use App\Support\PublicId;
use App\Support\Sessions\CategoryDetails;

/**
 * The categories of session a test adds, for a test of a part that reads them through their contract
 * alone. Each category is given the next row key and a random public id, as the categories part gives
 * them.
 */
final class FakeCategoryRepository implements CategoryRepository
{
    /** @var array<int, CategoryDetails> Each category added, by its row key. */
    private array $categories = [];

    /**
     * Add a category.
     *
     * @param  string  $name  Its name: a placeholder, never a real category's.
     * @param  bool  $retired  Whether it is retired.
     * @return CategoryDetails The category added.
     */
    public function add(string $name = 'Sample category', bool $retired = false): CategoryDetails
    {
        $category = new CategoryDetails(count($this->categories) + 1, PublicId::fromStream(random_bytes(...))->value, $name, $retired);
        $this->categories[$category->key] = $category;

        return $category;
    }

    /**
     * The category a public id names, retired or not.
     *
     * @param  string  $categoryId  The category's public id.
     */
    #[\Override]
    public function find(string $categoryId): ?CategoryDetails
    {
        foreach ($this->categories as $category) {
            if ($category->id === $categoryId) {
                return $category;
            }
        }

        return null;
    }

    /**
     * The categories that row keys name, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CategoryDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        return array_intersect_key($this->categories, array_flip($keys));
    }
}
