<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationListing;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Api\Page;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * List the catalogue of notifications (docs/design.md NTF-1, MSG-2, D201): each with the hook that
 * triggers it, who is told, its channels, whether it can be turned off, when it goes, and its long and its
 * short version where its channels carry them, in key order.
 */
final readonly class ListNotifications
{
    /**
     * @param  NotificationListing  $listing  The catalogue, paged.
     * @param  NotificationWordings  $wordings  Each one's wording and destinations.
     * @param  NotificationRoles  $roles  The roles each tells.
     */
    public function __construct(
        private NotificationListing $listing,
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
    ) {}

    /**
     * One page of the catalogue.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Notification>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $this->listing->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        // The wording and the destinations of the page's notifications are read once for the page.
        $entries = $page->items;
        $wordings = $this->wordings->wordingsOfEach($entries);
        $destinations = $this->wordings->destinationsOfEach($entries);

        return $page->withItems(array_map(fn (NotificationEntry $entry): Notification => Notification::of($entry, $this->roles->roleIdsOf($entry), $wordings[$entry->key], $destinations[$entry->key]), $page->items));
    }
}
