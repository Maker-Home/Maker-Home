<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * An event's canceling, and why (docs/design.md EVT-8). A published event that is canceled stays on the
 * calendar, marked so, until it is over.
 */
final readonly class CalendarCancellation
{
    /**
     * @param  \DateTimeInterface  $canceledAt  When it was canceled.
     * @param  string  $reason  Why, as people read it.
     */
    public function __construct(
        public \DateTimeInterface $canceledAt,
        public string $reason,
    ) {}
}
