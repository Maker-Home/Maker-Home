<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * One page of the times areas are taken by private uses (docs/design.md EVT-26, API-5): one item for each
 * meeting that starts on a day of the span asked, in the order of its start.
 */
final readonly class AreaBusyTimeList
{
    /**
     * @param  list<AreaBusyTime>  $items  The busy times.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
