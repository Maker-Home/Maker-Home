<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\ReadNotificationNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Notifications\NotificationListing;
use App\Support\Notifications\NotificationEntry;
use App\Support\RecordKey;

/**
 * Read where a notification stands in the catalogue of notifications (docs/design.md ADM-1, NTF-1): the
 * notifications before and after it in the list's own order, by key, its place and the total, so that a
 * notification's page can step through the list. The list shows every caller who may read it the whole
 * catalogue, or the notifications its search and filters keep, so the read takes the list's search and
 * filters and is read as the list is, under its permission. A key the catalogue does not declare is not found, as reading the notification is. Each
 * neighbor is named by its key, as the notification's path names it, and by that key again as its name, the
 * one field of the list's row that names it. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadNotificationNeighbors
{
    /**
     * @param  NotificationListing  $listing  The list.
     */
    public function __construct(private NotificationListing $listing) {}

    /**
     * The notification's place.
     *
     * @param  ReadNotificationNeighborsRequest  $request  The list's search and filters.
     * @param  NotificationEntry  $notificationKey  The notification the path named.
     */
    public function __invoke(ReadNotificationNeighborsRequest $request, NotificationEntry $notificationKey): ListNeighbors
    {
        $neighbors = $this->listing->neighbors($notificationKey, $request->filter());

        return ListNeighbors::of($neighbors->map(static fn (NotificationEntry $entry): ListNeighbor => new ListNeighbor(RecordKey::of($entry->key, NotificationEntry::KEY_SHAPE), $entry->key)));
    }
}
