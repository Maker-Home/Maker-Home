<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\Listings;

use App\ApiClient\ApiPool;
use App\ApiClient\EventListing;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Events\ListingWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/listings/{publisherId}/posting`: the form that marks a listing posted by
 * hand (markEventListingPosted, docs/design.md EVT-38, QUE-3), a page of its own that opens in the modal
 * over the event's page: one field, "Address of the listing", optional, and Save ({@see MarkListing}). Its
 * title is the press that opened it, by what is due at the place: Mark as posted, Mark as changed or Mark
 * as canceled. The event and its listing are read with readEvent.
 */
final readonly class ShowMarkListing
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $eventId  The event, from the path.
     * @param  string  $publisherId  The place, from the path.
     *
     * @throws NotFoundHttpException For a place the event has no listing at.
     */
    public function __invoke(string $eventId, string $publisherId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', 'Mark as posted');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', 'Mark as posted');
        }
        $listing = array_values(array_filter($event->listings ?? [], static fn (EventListing $listing): bool => $listing->publisher->id === $publisherId))[0] ?? null;
        if ($listing === null) {
            throw new NotFoundHttpException('The event has no listing at that place.');
        }

        return new Response($this->views->make('admin.events.listings.mark', [
            'event' => $event,
            'listing' => $listing,
            'title' => ListingWords::mark($listing->due) ?? 'Mark as posted',
        ])->render());
    }
}
