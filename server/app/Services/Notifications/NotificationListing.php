<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * The catalogue of notifications as a list an admin reads (docs/design.md NTF-1, API-5): in key order,
 * paged by a cursor that names the last key of the page before.
 */
final readonly class NotificationListing
{
    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  CursorPager  $pager  Seals and opens cursors.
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
        $after = null;
        if ($page->cursor !== null) {
            // A cursor another list sealed opens here too; it names no notification, and is refused.
            $after = $this->pager->open($page->cursor)?->toArray()['notificationKey'] ?? null;
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $all = $this->catalogue->all();
        $entries = array_values(array_filter($all, static fn (NotificationEntry $entry): bool => $after === null || strcmp($entry->key, $after) > 0));
        $chosen = array_slice($entries, 0, $page->limit);
        $last = end($chosen);
        $next = count($entries) > $page->limit && $last !== false ? $this->pager->seal(new Cursor(['notificationKey' => $last->key])) : null;

        return Page::counted($chosen, $next, $page, count($all));
    }
}
