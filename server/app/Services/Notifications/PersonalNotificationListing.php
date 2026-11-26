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
 * The notifications a person chooses for, as a list (docs/design.md NTF-3, API-5): every one of the
 * catalogue that tells people one by one, in key order, paged by a cursor that names the last key of the
 * page before. A post to a shared place is nobody's to choose, so it is not listed.
 */
final readonly class PersonalNotificationListing
{
    /** The name the cursor keeps the last key under, which no other list's cursor holds. */
    private const string CURSOR_KEY = 'personalNotificationKey';

    /**
     * @param  NotificationCatalogue  $catalogue  The notifications.
     * @param  CursorPager  $pager  Seals and opens cursors.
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
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->toArray()[self::CURSOR_KEY] ?? null;
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $personal = array_values(array_filter($this->catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->audience->isPersonal()));
        $entries = array_values(array_filter($personal, static fn (NotificationEntry $entry): bool => $after === null || strcmp($entry->key, $after) > 0));
        $chosen = array_slice($entries, 0, $page->limit);
        $last = end($chosen);
        $next = count($entries) > $page->limit && $last !== false ? $this->pager->seal(new Cursor([self::CURSOR_KEY => $last->key])) : null;

        return Page::counted($chosen, $next, $page, count($personal));
    }
}
