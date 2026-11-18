<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * An event's terms, as the calendar gives them to every caller (docs/design.md EVT-3, EVT-7, EVT-8;
 * proposal N3 of the plan): when registration closes, until when a cancel gives back everything, and the
 * share given back after that until the event starts. They are the event's own terms, which a move changes
 * nothing of: what holds for a registration is its own answer (EVT-8).
 */
final readonly class CalendarTerms
{
    /**
     * @param  int  $cancelHoursBefore  The hours before the first meeting that the full refund ends.
     * @param  int  $refundPercentAfter  The share of what was paid given back after that, in whole percent.
     * @param  ?\DateTimeInterface  $fullRefundUntil  The moment the full refund ends by the event's own terms, its cancellation deadline; null for an event with no meeting yet.
     * @param  ?\DateTimeInterface  $registrationClosesAt  When registration closes: the moment the event states, or its start; null for an event with no meeting yet.
     */
    public function __construct(
        public int $cancelHoursBefore,
        public int $refundPercentAfter,
        public ?\DateTimeInterface $fullRefundUntil,
        public ?\DateTimeInterface $registrationClosesAt,
    ) {}
}
