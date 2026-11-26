<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventCategories\EventCategoryHeading;
use App\Http\Resources\EventCategories\EventCategoryHeadingList;
use App\Services\EventCategories\EventCategories;
use App\Support\Refusal;

/**
 * List the categories of event (docs/design.md EVT-29, EVT-2): those not retired, by name, each its id and
 * its name and nothing else, which the calendar is filtered by. Anyone may read them, signed in or not,
 * and every caller is answered the same. A retired category is listed nowhere.
 */
final readonly class ListEventCategories
{
    /**
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(private EventCategories $categories) {}

    /**
     * One page of the categories.
     *
     * @param  PagedListRequest  $request  The page.
     * @return EventCategoryHeadingList|Refusal A refusal with code `malformed` for a cursor this list did
     *                                          not give.
     */
    public function __invoke(PagedListRequest $request): EventCategoryHeadingList|Refusal
    {
        $page = $this->categories->inUse($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventCategoryHeadingList(array_map(EventCategoryHeading::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
