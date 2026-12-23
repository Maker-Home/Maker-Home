<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListPeopleSet;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;

/**
 * List the sets of people a computed mailing list may be (MSG-3): each set some part answers but
 * those a document's audience alone may be ({@see PeopleSetKey::readsWithDocument()}) and those sessions alone follow
 * ({@see PeopleSetKey::sessionsAlone()}), in the catalogue's order,
 * with the type of record it is chosen with and what it is in words. Held whole and paged by the shared
 * pager.
 */
final readonly class ListPeopleSets
{
    /**
     * @param  PeopleSets  $sets  The sets.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PeopleSets $sets,
        private CursorPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<MailingListPeopleSet>|Refusal A refusal with code `invalidArgument` for a cursor this list
     *                                            did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $request->page();
        $keys = array_values(array_filter($this->sets->keys(), static fn (PeopleSetKey $key): bool => ! $key->readsWithDocument() && ! in_array($key, PeopleSetKey::sessionsAlone(), true)));
        $sliced = $this->pager->slice($keys, $page, static fn (PeopleSetKey $set): string => $set->value, boundTo: 'peopleSets');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(static fn (PeopleSetKey $set): MailingListPeopleSet => new MailingListPeopleSet($set, $set->recordType(), $set->words()), $sliced->items));
    }
}
