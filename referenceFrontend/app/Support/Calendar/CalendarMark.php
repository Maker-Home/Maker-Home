<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\Enums\CalendarTone;

/**
 * One small mark on a line of the calendar after its first: another of its categories, or that it was
 * moved or canceled. The words are the server's (a category's name) or the screen's own ("Moved").
 */
final readonly class CalendarMark
{
    /**
     * @param  string  $words  What the mark says.
     * @param  CalendarTone  $tone  Its colour.
     */
    public function __construct(
        public string $words,
        public CalendarTone $tone,
    ) {}
}
