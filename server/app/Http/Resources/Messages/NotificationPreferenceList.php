<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of what a person chose for each notification that tells people one by one, in the order of
 * the notifications' keys (docs/design.md NTF-3, API-5).
 */
final readonly class NotificationPreferenceList
{
    /**
     * @param  list<NotificationPreference>  $items  One for each notification, by its key.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
