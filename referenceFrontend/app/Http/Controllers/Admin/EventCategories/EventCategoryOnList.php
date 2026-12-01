<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\EventCategories;

use App\ApiClient\ApiPool;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\Refusal;

/**
 * One category as the API's list answers it (listEventCategories), found by its id, for the form that renames it: the
 * API reads no single category, so its pages are read in turn until the category is on one. A category that is on
 * no page, a retired one or an id that names none, is not found.
 */
final readonly class EventCategoryOnList
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read before the category is taken as not found. */
    private const int PAGES = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The category.
     *
     * @param  string  $eventCategoryId  Its id.
     * @return EventCategoryHeading|Refusal|null The category; the API's refusal of the list; null when no page holds it.
     */
    public function find(string $eventCategoryId): EventCategoryHeading|Refusal|null
    {
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $categories = $this->pool->listEventCategories($cursor, self::PAGE)->answer();
            if ($categories instanceof Refusal) {
                return $categories;
            }
            foreach ($categories->items as $category) {
                if ($category->id === $eventCategoryId) {
                    return $category;
                }
            }
            $cursor = $categories->nextCursor;
            if ($cursor === null) {
                return null;
            }
        }

        return null;
    }
}
