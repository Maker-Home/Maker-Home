<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Categories;

use App\Contracts\Sessions\ComingSessionCounts;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Categories\CategoryHeading;
use App\Http\Resources\Categories\CategoryHeadingList;
use App\Models\Categories\Category as CategoryRecord;
use App\Services\Categories\Categories;
use App\Support\Refusal;

/**
 * List the categories of program (docs/design.md EVT-29, EVT-2): those not retired, by name, each its id,
 * which the calendar is filtered by, its name, and how many coming sessions name it, as every caller sees
 * them whole on the calendar. Anyone may read them, signed in or not, and every caller is answered the
 * same. A retired category is listed nowhere.
 */
final readonly class ListCategories
{
    /**
     * @param  Categories  $categories  The categories.
     * @param  ComingSessionCounts  $counts  How many coming sessions name each.
     */
    public function __construct(private Categories $categories, private ComingSessionCounts $counts) {}

    /**
     * One page of the categories.
     *
     * @param  PagedListRequest  $request  The page.
     * @return CategoryHeadingList|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                     not give.
     */
    public function __invoke(PagedListRequest $request): CategoryHeadingList|Refusal
    {
        $page = $this->categories->inUse($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $counts = $this->counts->countByCategory(array_map(static fn (CategoryRecord $category): int => $category->id, $page->items));

        return new CategoryHeadingList(array_map(static fn (CategoryRecord $category): CategoryHeading => CategoryHeading::of($category, $counts[$category->id] ?? 0), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
