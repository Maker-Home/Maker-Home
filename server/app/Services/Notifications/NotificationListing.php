<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * The catalogue of notifications as a list an admin reads (docs/design.md NTF-1, API-5): in key order,
 * held whole and paged by the shared pager.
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
     * One page of the catalogue.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<NotificationEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        return $this->pager->slice($this->catalogue->all(), $page, static fn (NotificationEntry $entry): string => $entry->key, boundTo: 'notifications');
    }
}
