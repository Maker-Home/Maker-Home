<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionListings;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SessionListings\SessionPublisher;
use App\Http\Resources\SessionListings\SessionPublisherList;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;
use App\Support\SessionListings\SessionListingDestination;

/**
 * List the destinations a session can be posted to now (docs/design.md EVT-13, EVT-38, SLK-5), by name: each
 * session publisher in use, and each message transport in use that posts to a destination and has one set on
 * the post of a session, each with whether it posts each type of program by default. The list is worked out from the plugins, so it is held whole and paged by the
 * shared pager.
 */
final readonly class ListSessionPublishers
{
    /**
     * @param  SessionListingDestinations  $destinations  The destinations.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SessionPublisherDefaultRepository  $defaults  Each destination's defaults.
     */
    public function __construct(
        private SessionListingDestinations $destinations,
        private CursorPager $pager,
        private SessionPublisherDefaultRepository $defaults,
    ) {}

    /**
     * One page of the destinations.
     *
     * @param  PagedListRequest  $request  The page.
     * @return SessionPublisherList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): SessionPublisherList|Refusal
    {
        $page = $request->page();
        $sliced = $this->pager->slice($this->destinations->all(), $page, static fn (SessionListingDestination $destination): string => $destination->name(), boundTo: 'sessionPublishers');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $items = array_map(fn (SessionListingDestination $destination): SessionPublisher => SessionPublisher::of($destination, $this->defaults->ofPlace($destination)), $sliced->items);

        return new SessionPublisherList($items, $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore);
    }
}
