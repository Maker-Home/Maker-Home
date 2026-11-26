<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Enums\Activity\ActivityType;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of a person's activity (docs/design.md ADM-2, R525, API-5): the lines, newest first and at one
 * moment in the order of the types, the cursor of the next page, the types this caller is offered and the
 * types of this page that were held back for want of a reauthentication.
 */
final readonly class ActivityPage
{
    /**
     * @param  list<ActivityEntry>  $entries  The lines, in the list's order.
     * @param  ?string  $nextCursor  The sealed point of the last line given; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     * @param  list<ActivityType>  $offered  Every type whose permission the caller holds for the person
     *                                       and that some part gives, in the order of the types.
     * @param  list<ActivityType>  $waitingOnReauthentication  The types asked for that were held back because the
     *                                                         caller has not given a recent reauthentication.
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
        public array $offered,
        public array $waitingOnReauthentication,
    ) {}
}
