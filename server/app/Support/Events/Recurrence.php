<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\RecurrenceFrequency;

/**
 * An event's recurrence (docs/design.md EVT-15), in the parts of the calendar standard's rule that the
 * organization offers: how often, every so many of them, on which days, and when it ends, from the first
 * meeting of the event repeated. {@see RecurrenceRule} writes it as the standard's text, reads it back and
 * gives its dates.
 */
final readonly class Recurrence
{
    /**
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them, 1 for each.
     * @param  list<string>  $byDay  The weekdays, `MO` to `SU`, of a weekly one; or one numbered weekday, such as `2SA` or `-1FR`, of a monthly one; empty for none.
     * @param  list<int>  $byMonthDay  The one day of the month of a monthly one; empty for none.
     * @param  ?int  $count  How many events it holds, the event repeated among them; null where it ends on a day or never.
     * @param  ?string  $until  The day it ends, `Y-m-d` where the organization is; null where it ends by a count or never.
     * @param  \DateTimeImmutable  $start  The first meeting of the event it starts from, as the organization's clock shows it, in the organization's time zone.
     */
    public function __construct(
        public RecurrenceFrequency $frequency,
        public int $interval,
        public array $byDay,
        public array $byMonthDay,
        public ?int $count,
        public ?string $until,
        public \DateTimeImmutable $start,
    ) {}
}
