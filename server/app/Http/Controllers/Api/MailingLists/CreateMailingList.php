<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\CreateMailingListRequest;
use App\Http\Resources\MailingLists\MailingListView;
use App\Services\MailingLists\MailingListRepository;
use App\Services\MailingLists\MailingListResources;
use App\Support\Refusal;

/**
 * Make a mailing list (docs/design.md MSG-3): a computed list, which names the set of people it is and is
 * worked out when used, or a subscribed list, which people join and leave, and may be open for the public
 * to ask to join. A list made here is in this system's charge. The idempotency key is required, so a list
 * sent twice is made once.
 */
final readonly class CreateMailingList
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
     * Make it.
     *
     * @param  CreateMailingListRequest  $request  The list.
     * @return MailingListView|Refusal A refusal with code `unknownReference` naming `peopleSet` for a set
     *                                 that names nothing on record.
     */
    public function __invoke(CreateMailingListRequest $request): MailingListView|Refusal
    {
        $list = $this->lists->create($request->writing());

        return $list instanceof Refusal ? $list : $this->resources->view($list);
    }
}
