<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Http\Resources\EventCategories\EventCategory;
use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Services\EventCategories\EventCategories;

/**
 * Retire a category of event (docs/design.md EVT-29): from now on it is listed nowhere and offered to no
 * new event. It is kept, and the events that name it go on showing its name, so retiring is never refused
 * for them. A category retired already is answered as it is, as the first call answered it.
 */
final readonly class RetireEventCategory
{
    /**
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(private EventCategories $categories) {}

    /**
     * Retire it.
     *
     * @param  EventCategoryRecord  $eventCategoryId  The category the path names, retired or not.
     */
    public function __invoke(EventCategoryRecord $eventCategoryId): EventCategory
    {
        return EventCategory::of($this->categories->retire($eventCategoryId));
    }
}
