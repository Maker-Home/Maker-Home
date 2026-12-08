<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Contracts\EventGround\ComingEventCounts;
use App\Http\Requests\EventCategories\ChangeEventCategoryRequest;
use App\Http\Resources\EventCategories\EventCategoryHeading;
use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Services\EventCategories\EventCategories;

/**
 * Rename a category of event (docs/design.md EVT-29). A retired category is renamed too, since the events
 * that name it go on showing its name. A name that is the one it has changes nothing. The answer is its row in
 * the list of categories, with its new tag.
 */
final readonly class ChangeEventCategory
{
    /**
     * @param  EventCategories  $categories  The categories.
     * @param  ComingEventCounts  $counts  How many coming events name it.
     */
    public function __construct(private EventCategories $categories, private ComingEventCounts $counts) {}

    /**
     * Rename it.
     *
     * @param  ChangeEventCategoryRequest  $request  Its new name.
     * @param  EventCategoryRecord  $eventCategoryId  The category the path names, retired or not.
     */
    public function __invoke(ChangeEventCategoryRequest $request, EventCategoryRecord $eventCategoryId): EventCategoryHeading
    {
        $category = $this->categories->rename($eventCategoryId, $request->name());

        return EventCategoryHeading::of($category, $this->counts->byCategory([$category->id])[$category->id] ?? 0);
    }
}
