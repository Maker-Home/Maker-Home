<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventCategoryHeadingList;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The categories the list of events is filtered by (docs/design.md ADM-1, listEventCategories): the
 * API's, which anyone may read, up to the largest page it gives.
 */
final readonly class EventCategoryChoices implements RecordChoices
{
    /** The most categories offered: the largest page the API gives. */
    private const int CATEGORIES = 200;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The categories, each name by its id.
     *
     * @return ?array<string, string> Null where the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $categories = $this->api->listEventCategories(limit: self::CATEGORIES);
        if (! $categories instanceof EventCategoryHeadingList) {
            return null;
        }
        $choices = [];
        foreach ($categories->items as $category) {
            $choices[$category->id] = $category->name;
        }

        return $choices;
    }
}
