<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of the mailing lists that concern a person, the first made first (MSG-5, POR-9, API-5), with,
 * beside it on every page, whether they have an email address known to be theirs and whether it left every
 * list.
 */
#[Example(['addressKnown' => true, 'unsubscribedFromEveryList' => false, 'nextCursor' => null, 'previousCursor' => null])]
final readonly class MailingListOptionList
{
    /**
     * @param  bool  $addressKnown  Whether the person has an email address known to be theirs, which is what lists are sent to; without one nothing is sent, nothing can be chosen and no list is given.
     * @param  bool  $unsubscribedFromEveryList  Whether that address's last act was to leave every list.
     * @param  list<MailingListOption>  $items  The lists, the first made first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many lists the list holds for this caller under the filter sent; left out unless `returnTotalSize` is sent.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped short and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public bool $addressKnown,
        public bool $unsubscribedFromEveryList,
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
