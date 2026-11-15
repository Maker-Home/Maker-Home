<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

use App\Models\MailingLists\MailingList;

/**
 * One mailing list as an address's owner sees it (docs/design.md MSG-5): the list, whether the address is
 * sent it now, and whether the owner may change that here, which they may not for a list the import source
 * is still in charge of (MIG-25).
 */
final readonly class MailingListChoice
{
    /**
     * @param  MailingList  $list  The list.
     * @param  bool  $subscribed  Whether the address is sent it now.
     * @param  bool  $changeable  Whether the owner may change that here.
     */
    public function __construct(
        public MailingList $list,
        public bool $subscribed,
        public bool $changeable,
    ) {}
}
