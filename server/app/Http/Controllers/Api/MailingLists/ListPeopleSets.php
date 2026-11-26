<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListPeopleSet;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the sets of people a computed mailing list may be (docs/design.md MSG-3): each set some part answers but
 * those a document's audience alone may be ({@see PeopleSetKey::readsWithDocument()}), in the catalogue's order,
 * with the type of record it is chosen with and what it is in words. Paged by the set it stopped at, sealed as
 * every cursor is.
 */
final readonly class ListPeopleSets
{
    /**
     * @param  PeopleSets  $sets  The sets.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PeopleSets $sets,
        private CursorPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<MailingListPeopleSet>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $request->page();
        $keys = array_values(array_filter($this->sets->keys(), static fn (PeopleSetKey $key): bool => ! $key->readsWithDocument()));
        $from = 0;
        if ($page->cursor !== null) {
            $after = PeopleSetKey::tryFrom((string) $this->pager->open($page->cursor)?->parameter('set'));
            $at = $after === null ? false : array_search($after, $keys, true);
            if ($at === false) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
            $from = $at + 1;
        }
        $items = array_slice($keys, $from, $page->limit);
        $last = end($items);
        $nextCursor = $from + $page->limit < count($keys) && $last instanceof PeopleSetKey ? $this->pager->seal(new Cursor(['set' => $last->value])) : null;

        return Page::counted(array_map(static fn (PeopleSetKey $set): MailingListPeopleSet => new MailingListPeopleSet($set, $set->recordType(), $set->words()), $items), $nextCursor, $page, count($keys));
    }
}
