<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\ChangeMailingListRequest;
use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListAnswers;
use App\Services\MailingLists\MailingListBook;
use App\Support\Refusal;

/**
 * Change a mailing list (docs/design.md MSG-3, MIG-25): its name, what it is for, whether the public may ask
 * to join it, or retire it. A list the import source is in charge of is read-only here until this takes it
 * into this system's charge, which is done once and for good: a list is never handed back, and from then on
 * the import leaves it alone.
 */
final readonly class ChangeMailingList
{
    /**
     * @param  MailingListBook  $lists  The lists.
     * @param  MailingListAnswers  $answers  The answer.
     */
    public function __construct(
        private MailingListBook $lists,
        private MailingListAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeMailingListRequest  $request  The change.
     * @param  MailingList  $mailingListId  The list the path names.
     * @return MailingListView|Refusal A refusal with code `inChargeElsewhere` for a change of a list the
     *                                 import source is in charge of, and `malformed` for opening a computed
     *                                 list to the public or changing a retired list.
     */
    public function __invoke(ChangeMailingListRequest $request, MailingList $mailingListId): MailingListView|Refusal
    {
        $list = $this->lists->change($mailingListId, $request->change());

        return $list instanceof Refusal ? $list : $this->answers->view($list);
    }
}
