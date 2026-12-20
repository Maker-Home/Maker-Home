<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\Notifications\NotificationGroup;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * The catalogue of notifications as a list an admin reads (docs/design.md NTF-1, API-5): in key order,
 * held whole and paged by the shared pager, the whole of it or one group's. A cursor is bound to the group it
 * was given for.
 */
final readonly class NotificationListing
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private NotificationCatalogue $catalogue,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the catalogue, or of one group's notifications.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?NotificationGroup  $group  Only the notifications of this group; null for all.
     * @return Page<NotificationEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?NotificationGroup $group = null): Page|Refusal
    {
        return $this->pager->slice($this->entries($group), $page, self::keyOf(...), boundTo: $group === null ? 'notifications' : 'notifications:'.$group->value);
    }

    /**
     * Where a notification stands in the catalogue, as {@see self::page()} pages it: the notifications on either side,
     * its place and the total, worked out from the same catalogue in the same order by the pager's function for
     * a list held whole.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  ?NotificationGroup  $group  Only the notifications of this group; null for all.
     * @return Neighbors<NotificationEntry>
     */
    public function neighbors(NotificationEntry $entry, ?NotificationGroup $group = null): Neighbors
    {
        return $this->pager->heldNeighbors($this->entries($group), $entry->key, self::keyOf(...));
    }

    /**
     * The catalogue in key order, or one group's notifications.
     *
     * @param  ?NotificationGroup  $group  Only the notifications of this group; null for all.
     * @return list<NotificationEntry>
     */
    private function entries(?NotificationGroup $group): array
    {
        $all = $this->catalogue->all();

        return $group === null ? $all : array_values(array_filter($all, static fn (NotificationEntry $entry): bool => $entry->group === $group));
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
