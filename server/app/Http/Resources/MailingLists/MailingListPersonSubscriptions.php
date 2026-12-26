<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Support\Contract\Example;

/**
 * What a person is sent of the mailing lists, at the email address known to be theirs (MSG-5,
 * POR-9): whether they have such an address, whether it left every list, and each list that
 * concerns them.
 */
#[Example(['addressKnown' => true, 'unsubscribedFromEveryList' => false])]
final readonly class MailingListPersonSubscriptions
{
    /**
     * @param  bool  $addressKnown  Whether the person has an email address known to be theirs, which is what lists are sent to; without one nothing is sent and nothing can be chosen.
     * @param  bool  $unsubscribedFromEveryList  Whether that address's last act was to leave every list.
     * @param  list<MailingListOption>  $lists  The lists that concern them, the first made first.
     */
    public function __construct(
        public bool $addressKnown,
        public bool $unsubscribedFromEveryList,
        public array $lists,
    ) {}
}
