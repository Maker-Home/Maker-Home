<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Enums\Sessions\RecurrenceFrequency;
use App\Support\Contract\Example;
use App\Support\Sessions\Recurrence;
use App\Support\Sessions\RecurrenceRule;

/**
 * How a session's run recurs (EVT-15), in the calendar standard's terms, as kept on the run's
 * first session: how often, every so many of them, on which days, and when it ends. It is read from the rule
 * the run's first session keeps, from the start of the session last repeated.
 */
#[Example(['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['SA'], 'byMonthDay' => [], 'count' => 4, 'until' => null])]
final readonly class SessionRecurrence
{
    /**
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them, 1 for each.
     * @param  list<string>  $byDay  The weekdays of a weekly one, `MO` to `SU`, Monday first; the one numbered weekday of a monthly one, such as `2SA` or `-1FR`; empty where none is named.
     * @param  list<int>  $byMonthDay  The one day of the month of a monthly one; empty where none is named.
     * @param  ?int  $count  How many sessions it holds, counting the session it started from; null where it ends on a day or never.
     * @param  ?string  $until  The day it ends, `Y-m-d` where the organization is; null where it ends by a count or never.
     */
    public function __construct(
        public RecurrenceFrequency $frequency,
        public int $interval,
        public array $byDay,
        public array $byMonthDay,
        public ?int $count,
        public ?string $until,
    ) {}

    /**
     * The answer for a kept rule.
     *
     * @param  ?string  $text  The rule, as the run's first event keeps it; null for none.
     * @return ?self Null for a session of no run, or of a run whose first session keeps no rule.
     */
    public static function ofText(?string $text): ?self
    {
        if ($text === null) {
            return null;
        }
        $recurrence = RecurrenceRule::fromText($text);

        return self::of($recurrence);
    }

    /**
     * The answer for a recurrence.
     *
     * @param  Recurrence  $recurrence  The recurrence.
     */
    public static function of(Recurrence $recurrence): self
    {
        return new self($recurrence->frequency, $recurrence->interval, $recurrence->byDay, $recurrence->byMonthDay, $recurrence->count, $recurrence->until);
    }
}
