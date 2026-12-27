<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of the mailing lists that concern an address, the first made first, as the page a link to manage
 * its subscriptions shows them (MSG-5, SEC-32, API-5), with, beside it on every page, the address and whether it
 * left every list. It holds no field of any person: the address is the link's subject.
 */
#[Example(['address' => 'member@example.org', 'unsubscribedFromEveryList' => false, 'nextCursor' => null, 'previousCursor' => null])]
final readonly class MailingListAddressOptionList
{
    /**
     * @param  string  $address  The address, in lower case.
     * @param  bool  $unsubscribedFromEveryList  Whether its last act was to leave every list.
     * @param  list<MailingListOption>  $items  The lists, the first made first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many lists the list holds under the filter sent; left out unless `returnTotalSize` is sent.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped short and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public string $address,
        public bool $unsubscribedFromEveryList,
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
