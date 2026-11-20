<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\ListMailingListsRequest;
use App\Http\Resources\MailingLists\MailingListView;
use App\Services\MailingLists\MailingListAnswers;
use App\Services\MailingLists\MailingListBook;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the mailing lists (docs/design.md MSG-3, MIG-25, W-57, API-25): the public's page to join a list, and
 * the admin's list of every list. The first made first.
 *
 * Anyone may call it, and it lists for each caller the lists they may read. A caller who holds the permission
 * to view the lists or to manage them is given every list, retired ones included, each whole, with its size now
 * and who is in charge of it. Anyone else, a caller with no credential, a link's token and a key without either
 * permission included, is given the lists that take a sign-up from the public (a subscribed list, open to the
 * public, in use and in this system's charge), each with its name, what it is for and nothing about who is on
 * it. A personal token lists what its person would.
 */
final readonly class ListMailingLists
{
    /**
     * @param  MailingListBook  $lists  The lists.
     * @param  MailingListAnswers  $answers  The answer for each.
     */
    public function __construct(
        private MailingListBook $lists,
        private MailingListAnswers $answers,
    ) {}

    /**
     * One page of the caller's lists.
     *
     * @param  ListMailingListsRequest  $request  The filter and the page.
     * @return Page<MailingListView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMailingListsRequest $request): Page|Refusal
    {
        $readsEvery = $this->lists->readsEvery(Caller::of($request));
        $page = $this->lists->readable($readsEvery, $request->page(), $request->takesSignUps());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->views($page->items, $readsEvery), $page->nextCursor);
    }
}
