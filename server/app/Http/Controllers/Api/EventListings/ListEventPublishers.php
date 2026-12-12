<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventListings;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventListings\EventPublisher;
use App\Http\Resources\EventListings\EventPublisherList;
use App\Services\EventListings\EventListingPlaces;
use App\Services\EventListings\EventPublisherDefaultRepository;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\EventListings\EventListingPlace;
use App\Support\Refusal;

/**
 * List the places an event can be posted to now (docs/design.md EVT-13, EVT-38, SLK-5), by name: each
 * event publisher in use, and each message transport in use that posts to a shared place and has one set on
 * the post of an event, each with whether it posts each type of event by default. The list is worked out from the plugins, so it is held whole and paged by the
 * shared pager.
 */
final readonly class ListEventPublishers
{
    /**
     * @param  EventListingPlaces  $places  The places.
     * @param  CursorPager  $pager  Pages the list.
     * @param  EventPublisherDefaultRepository  $defaults  Each place's defaults.
     */
    public function __construct(
        private EventListingPlaces $places,
        private CursorPager $pager,
        private EventPublisherDefaultRepository $defaults,
    ) {}

    /**
     * One page of the places.
     *
     * @param  PagedListRequest  $request  The page.
     * @return EventPublisherList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): EventPublisherList|Refusal
    {
        $page = $request->page();
        $sliced = $this->pager->slice($this->places->all(), $page, static fn (EventListingPlace $place): string => $place->name(), boundTo: 'eventPublishers');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $items = array_map(fn (EventListingPlace $place): EventPublisher => EventPublisher::of($place, $this->defaults->ofPlace($place)), $sliced->items);

        return new EventPublisherList($items, $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore);
    }
}
