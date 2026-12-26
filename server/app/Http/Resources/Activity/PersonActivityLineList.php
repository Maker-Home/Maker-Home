<?php

declare(strict_types=1);

namespace App\Http\Resources\Activity;

use App\Enums\Activity\ActivityType;
use App\Support\Activity\ActivityPage;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of a person's activity, newest first (ADM-2, API-5), with the types the
 * caller is offered and the types held back for want of a reauthentication.
 */
#[Example(['offeredTypes' => ['scan', 'toolSession', 'message', 'invoice', 'payment', 'membership'], 'waitingOnReauthentication' => []])]
final readonly class PersonActivityLineList
{
    /**
     * @param  list<PersonActivityLine>  $items  The lines, newest first; lines at one moment in the order of their types.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     * @param  list<ActivityType>  $offeredTypes  Every type the caller may be shown for this person, in the order of the types: the types a client offers to narrow the list to. A type waiting on a reauthentication is among them.
     * @param  list<ActivityType>  $waitingOnReauthentication  The types asked for whose lines were held back because the caller has not confirmed it is them lately. Once a recent reauthentication is given, the same call shows them.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
        public array $offeredTypes,
        public array $waitingOnReauthentication,
    ) {}

    /** The answer for a page. */
    public static function of(ActivityPage $page): self
    {
        return new self(
            array_map(PersonActivityLine::of(...), $page->entries),
            $page->nextCursor,
            $page->previousCursor,
            $page->totalSize,
            $page->totalSizeIsMore,
            $page->offered,
            $page->waitingOnReauthentication,
        );
    }
}
