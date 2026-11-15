<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Http\Requests\EventCategories\ChangeEventCategoryRequest;
use App\Http\Resources\EventCategories\EventCategory;
use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Services\EventCategories\EventCategories;

/**
 * Rename a category of event (docs/design.md EVT-29). A retired category is renamed too, since the events
 * that name it go on showing its name. A name that is the one it has changes nothing.
 */
final readonly class ChangeEventCategory
{
    /**
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(private EventCategories $categories) {}

    /**
     * Rename it.
     *
     * @param  ChangeEventCategoryRequest  $request  Its new name.
     * @param  EventCategoryRecord  $eventCategoryId  The category the path names, retired or not.
     */
    public function __invoke(ChangeEventCategoryRequest $request, EventCategoryRecord $eventCategoryId): EventCategory
    {
        return EventCategory::of($this->categories->rename($eventCategoryId, $request->name()));
    }
}
