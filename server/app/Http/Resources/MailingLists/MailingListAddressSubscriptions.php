<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

/**
 * What an address is sent, as the page a link to manage its subscriptions shows it (docs/design.md MSG-5,
 * R56): the address, whether it left every list, and each list that concerns it. It holds no field of any
 * person: the address is the link's subject.
 */
final readonly class MailingListAddressSubscriptions
{
    /**
     * @param  string  $address  The address, in lower case.
     * @param  bool  $unsubscribedFromEveryList  Whether its last act was to leave every list.
     * @param  list<MailingListOption>  $lists  The lists that concern it, the first made first.
     */
    public function __construct(
        public string $address,
        public bool $unsubscribedFromEveryList,
        public array $lists,
    ) {}
}
