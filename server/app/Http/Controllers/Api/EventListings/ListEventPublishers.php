<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventListings;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventListings\EventPublisher;
use App\Http\Resources\EventListings\EventPublisherList;
use App\Services\EventListings\EventListingPlaces;
use App\Services\EventListings\EventPublisherDefaultBook;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\EventListings\EventListingPlace;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the places an event can be posted to now (docs/design.md EVT-13, EVT-38, SLK-5), by name: each
 * event publisher in use, and each message transport in use that posts to a shared place and has one set on
 * the post of an event, each with whether it posts each type of event by default. The list is worked out from the plugins, so it is paged by the name it stopped at,
 * sealed as every cursor is.
 */
final readonly class ListEventPublishers
{
    /**
     * @param  EventListingPlaces  $places  The places.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     * @param  EventPublisherDefaultBook  $defaults  Each place's defaults.
     */
    public function __construct(
        private EventListingPlaces $places,
        private CursorPager $pager,
        private EventPublisherDefaultBook $defaults,
    ) {}

    /**
     * One page of the places.
     *
     * @param  PagedListRequest  $request  The page.
     * @return EventPublisherList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): EventPublisherList|Refusal
    {
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('name');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $all = $this->places->all();
        $matching = array_values(array_filter($all, static fn (EventListingPlace $place): bool => $after === null || strcmp($place->name(), $after) > 0));
        $items = array_map(fn (EventListingPlace $place): EventPublisher => EventPublisher::of($place, $this->defaults->ofPlace($place)), array_slice($matching, 0, $page->limit));
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof EventPublisher
            ? $this->pager->seal(new Cursor(['name' => $last->name]))
            : null;

        $counted = Page::counted($items, $nextCursor, $page, count($all));

        return new EventPublisherList($items, $nextCursor, $counted->totalSize, $counted->totalSizeIsMore);
    }
}
