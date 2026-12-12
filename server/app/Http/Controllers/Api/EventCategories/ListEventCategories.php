<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Contracts\Events\ComingEventCounts;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventCategories\EventCategoryHeading;
use App\Http\Resources\EventCategories\EventCategoryHeadingList;
use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Services\EventCategories\EventCategories;
use App\Support\Refusal;

/**
 * List the categories of event (docs/design.md EVT-29, EVT-2): those not retired, by name, each its id,
 * which the calendar is filtered by, its name, and how many coming events name it, as every caller sees
 * them whole on the calendar. Anyone may read them, signed in or not, and every caller is answered the
 * same. A retired category is listed nowhere.
 */
final readonly class ListEventCategories
{
    /**
     * @param  EventCategories  $categories  The categories.
     * @param  ComingEventCounts  $counts  How many coming events name each.
     */
    public function __construct(private EventCategories $categories, private ComingEventCounts $counts) {}

    /**
     * One page of the categories.
     *
     * @param  PagedListRequest  $request  The page.
     * @return EventCategoryHeadingList|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                          not give.
     */
    public function __invoke(PagedListRequest $request): EventCategoryHeadingList|Refusal
    {
        $page = $this->categories->inUse($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $counts = $this->counts->countByCategory(array_map(static fn (EventCategoryRecord $category): int => $category->id, $page->items));

        return new EventCategoryHeadingList(array_map(static fn (EventCategoryRecord $category): EventCategoryHeading => EventCategoryHeading::of($category, $counts[$category->id] ?? 0), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
