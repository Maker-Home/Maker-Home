<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\NotificationSwitches;
use App\Http\Requests\Messages\ListNotificationsRequest;
use App\Http\Resources\Messages\Notification;
use App\Services\Notifications\NotificationListing;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Support\Api\Page;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * List the catalogue of notifications (NTF-1, MSG-2): each with the hook that
 * triggers it, who is told, its channels, whether it can be turned off, when it goes, and its long and its
 * short version where its channels carry them, and whether it is on for the organization, in key order: the
 * whole catalogue, or the notifications its search and its filters of group and status keep.
 */
final readonly class ListNotifications
{
    /**
     * @param  NotificationListing  $listing  The catalogue, paged.
     * @param  NotificationWordings  $wordings  Each one's wording and destinations.
     * @param  NotificationRoles  $roles  The roles each tells.
     * @param  NotificationSwitches  $switches  Whether each is on.
     */
    public function __construct(
        private NotificationListing $listing,
        private NotificationWordings $wordings,
        private NotificationRoles $roles,
        private NotificationSwitches $switches,
    ) {}

    /**
     * One page of the catalogue.
     *
     * @param  ListNotificationsRequest  $request  The page, the search and the filters.
     * @return Page<Notification>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListNotificationsRequest $request): Page|Refusal
    {
        $page = $this->listing->page($request->page(), $request->filter());
        if ($page instanceof Refusal) {
            return $page;
        }

        // The wording, the destinations, the switches and the roles of the page's notifications are read once for the page.
        $entries = $page->items;
        $wordings = $this->wordings->wordingsOfEach($entries);
        $destinations = $this->wordings->destinationsOfEach($entries);
        $enabled = $this->switches->enabledOfEach($entries);
        $roles = $this->roles->roleIdsOfEach($entries);

        return $page->withItems(array_map(static fn (NotificationEntry $entry): Notification => Notification::of($entry, $roles[$entry->key], $wordings[$entry->key], $destinations[$entry->key], $enabled[$entry->key]), $page->items));
    }
}
