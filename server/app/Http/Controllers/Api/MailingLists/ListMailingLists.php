<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListAnswers;
use App\Services\MailingLists\MailingListBook;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List every mailing list, retired ones included, the first made first (docs/design.md MSG-3, MIG-25):
 * each with its size now and who is in charge of it.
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
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<MailingListView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $this->lists->all($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (MailingList $list): MailingListView => $this->answers->view($list), $page->items), $page->nextCursor);
    }
}
