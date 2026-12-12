<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListResources;

/**
 * Read one mailing list (docs/design.md MSG-3, MIG-25): what it is, its size now and who is in charge of it.
 */
final readonly class ReadMailingList
{
    /**
     * @param  MailingListResources  $resources  The answer.
     */
    public function __construct(private MailingListResources $resources) {}

    /**
     * Read it.
     *
     * @param  MailingList  $mailingListId  The list the path names.
     */
    public function __invoke(MailingList $mailingListId): MailingListView
    {
        return $this->resources->view($mailingListId);
    }
}
