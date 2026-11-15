<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListPublic;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListBook;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the mailing lists the public may ask to join (docs/design.md MSG-3, W-57): each subscribed list
 * that is open to the public, in use and in this system's charge, the first made first, with its name and
 * what it is for and nothing about who is on it. Anyone may read it.
 */
final readonly class ListPublicMailingLists
{
    /**
     * @param  MailingListBook  $lists  The lists.
     */
    public function __construct(private MailingListBook $lists) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<MailingListPublic>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $this->lists->takingSignUps($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(static fn (MailingList $list): MailingListPublic => MailingListPublic::of($list), $page->items), $page->nextCursor);
    }
}
