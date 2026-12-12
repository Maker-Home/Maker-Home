<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Contracts\Events\EventCategoryRepository;
use App\Support\Events\EventCategoryDetails;
use App\Support\PublicId;

/**
 * The categories of event a test adds, for a test of a part that reads them through their contract
 * alone. Each category is given the next row key and a random public id, as the categories part gives
 * them.
 */
final class FakeEventCategoryRepository implements EventCategoryRepository
{
    /** @var array<int, EventCategoryDetails> Each category added, by its row key. */
    private array $categories = [];

    /**
     * Add a category.
     *
     * @param  string  $name  Its name: a placeholder, never a real category's.
     * @param  bool  $retired  Whether it is retired.
     * @return EventCategoryDetails The category added.
     */
    public function add(string $name = 'Sample category', bool $retired = false): EventCategoryDetails
    {
        $category = new EventCategoryDetails(count($this->categories) + 1, PublicId::fromBits(random_bytes(16))->value, $name, $retired);
        $this->categories[$category->key] = $category;

        return $category;
    }

    /**
     * The category a public id names, retired or not.
     *
     * @param  string  $eventCategoryId  The category's public id.
     */
    #[\Override]
    public function find(string $eventCategoryId): ?EventCategoryDetails
    {
        foreach ($this->categories as $category) {
            if ($category->id === $eventCategoryId) {
                return $category;
            }
        }

        return null;
    }

    /**
     * The categories that row keys name, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, EventCategoryDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        return array_intersect_key($this->categories, array_flip($keys));
    }
}
