<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionListing;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Sessions\ListingWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/listings/{publisherId}/posting`: the form that marks a listing posted by
 * hand (markSessionListingPosted, docs/design.md EVT-38, QUE-3), a page of its own that opens in the modal
 * over the session's page: one field, "Address of the listing", optional, and Save ({@see MarkListing}). Its
 * title is the press that opened it, by what is due at the place: Mark as posted, Mark as changed or Mark
 * as canceled. The session and its listing are read with readSession.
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
     * @param  string  $sessionId  The session, from the path.
     * @param  string  $publisherId  The place, from the path.
     *
     * @throws NotFoundHttpException For a place the session has no listing at.
     */
    public function __invoke(string $sessionId, string $publisherId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', 'Mark as posted');
        if ($unopened !== null) {
            return $unopened;
        }
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', 'Mark as posted');
        }
        $listing = array_values(array_filter($session->listings ?? [], static fn (SessionListing $listing): bool => $listing->publisher->id === $publisherId))[0] ?? null;
        if ($listing === null) {
            throw new NotFoundHttpException('The session has no listing at that place.');
        }

        return new Response($this->views->make('admin.sessions.listings.mark', [
            'session' => $session,
            'listing' => $listing,
            'title' => ListingWords::mark($listing->due) ?? 'Mark as posted',
        ])->render());
    }
}
