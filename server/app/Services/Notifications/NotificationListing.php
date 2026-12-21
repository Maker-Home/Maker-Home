<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Notifications\NotificationStatus;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationFilter;
use App\Support\Refusal;

/**
 * The catalogue of notifications as a list an admin reads (docs/design.md NTF-1, API-5, ADM-1): in key order,
 * held whole and paged by the shared pager, the whole of it or those a filter keeps: a group, how each stands
 * for the organization, and words searched for. The filters narrow the held list before it is paged, and a
 * cursor is bound to the filters it was given for.
 */
final readonly class NotificationListing
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  CursorPager  $pager  Pages the list.
     * @param  NotificationSwitches  $switches  Whether each is on, read only where the list is filtered by it.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private CursorPager $pager,
        private NotificationSwitches $switches,
    ) {}

    /**
     * One page of the catalogue, or of the notifications a filter keeps.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  NotificationFilter  $filter  Which notifications are kept.
     * @return Page<NotificationEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                         not give for these filters.
     */
    public function page(PageRequest $page, NotificationFilter $filter = new NotificationFilter): Page|Refusal
    {
        return $this->pager->slice($this->entries($filter), $page, self::keyOf(...), boundTo: $filter->boundTo());
    }

    /**
     * Where a notification stands in the catalogue, as {@see self::page()} pages it: the notifications on either side,
     * its place and the total, worked out from the same catalogue in the same order by the pager's function for
     * a list held whole.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationFilter  $filter  Which notifications are kept.
     * @return Neighbors<NotificationEntry>
     */
    public function neighbors(NotificationEntry $entry, NotificationFilter $filter = new NotificationFilter): Neighbors
    {
        return $this->pager->heldNeighbors($this->entries($filter), $entry->key, self::keyOf(...));
    }

    /**
     * The catalogue in key order, or the notifications a filter keeps: the group and the words first, from the
     * catalogue alone, then, where statuses are asked for, the switches of those left, read at once.
     *
     * @param  NotificationFilter  $filter  Which notifications are kept.
     * @return list<NotificationEntry>
     */
    private function entries(NotificationFilter $filter): array
    {
        $kept = array_values(array_filter($this->catalogue->all(), $filter->keeps(...)));
        if ($filter->statuses === []) {
            return $kept;
        }
        $enabled = $this->switches->enabledOfEach($kept);

        return array_values(array_filter($kept, static fn (NotificationEntry $entry): bool => $filter->keepsStatus(NotificationStatus::of($entry->alwaysEnabled, $enabled[$entry->key]))));
    }

    /**
     * A notification's key, which no other notification of the catalogue has.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    private static function keyOf(NotificationEntry $entry): string
    {
        return $entry->key;
    }
}
