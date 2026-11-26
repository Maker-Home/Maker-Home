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
 * The notifications a person chooses for, as a list (docs/design.md NTF-3, API-5): every one of the
 * catalogue that tells people one by one, in key order, held whole and paged by the shared pager. A post to a
 * shared place is nobody's to choose, so it is not listed.
 */
final readonly class PersonalNotificationListing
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
     * One page of the notifications a person chooses for.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<NotificationEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        $personal = array_values(array_filter($this->catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->audience->isPersonal()));

        return $this->pager->slice($personal, $page, static fn (NotificationEntry $entry): string => $entry->key, boundTo: 'personalNotifications');
    }
}
