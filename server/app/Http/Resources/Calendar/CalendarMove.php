<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * The last time a published event was moved, and why (docs/design.md EVT-8).
 */
final readonly class CalendarMove
{
    /**
     * @param  \DateTimeInterface  $movedAt  When it was moved.
     * @param  string  $reason  Why, as people read it.
     */
    public function __construct(
        public \DateTimeInterface $movedAt,
        public string $reason,
    ) {}
}
