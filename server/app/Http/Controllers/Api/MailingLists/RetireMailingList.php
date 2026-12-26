<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\MailingListResources;
use App\Support\Refusal;

/**
 * Retire a mailing list (MSG-3, MIG-25): it is kept and listed with the retired lists, sent nothing and changed
 * no more, and it is never brought back. One retired already is answered as it stands. A list the import source
 * is in charge of is retired only once it is taken into this system's charge.
 */
final readonly class RetireMailingList
{
    /**
     * @param  MailingListRepository  $lists  The lists.
     * @param  MailingListResources  $resources  The answer.
     */
    public function __construct(
        private MailingListRepository $lists,
        private MailingListResources $resources,
    ) {}

    /**
     * Retire it.
     *
     * @param  MailingList  $mailingListId  The list the path names.
     * @return MailingListView|Refusal A refusal with code `inChargeElsewhere` for a list the import source is in
     *                                 charge of.
     */
    public function __invoke(MailingList $mailingListId): MailingListView|Refusal
    {
        $list = $this->lists->retire($mailingListId);

        return $list instanceof Refusal ? $list : $this->resources->view($list);
    }
}
