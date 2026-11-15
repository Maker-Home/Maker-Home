<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\CalendarTerms;

/**
 * An event's terms for canceling a registration, as the server states them (docs/design.md EVT-7), put
 * in the words a person reads: the closing line under the button ("Cancel up to two days before for a
 * full refund."), and, before a person cancels, what is given back if they cancel now. Every figure is the
 * server's: the hours before the start until which everything is given back, the moment that ends
 * (`fullRefundUntil`, which a move puts at the start), and the share given back after it. Nothing here
 * decides what is given back: canceling answers that, and its answer is what the page says afterwards.
 */
final class TermsWords
{
    /** Hours in a day. */
    private const int DAY = 24;

    /** Small numbers as a sentence writes them. */
    private const array NUMBERS = [2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten'];

    /**
     * The closing line under the button: until when a cancel gives back everything, and the share after.
     *
     * @param  CalendarTerms  $terms  The event's terms.
     * @param  ?\DateTimeImmutable  $starts  When its first meeting starts; null where it has none.
     */
    public static function closingLine(CalendarTerms $terms, ?\DateTimeImmutable $starts): string
    {
        $untilStart = $terms->cancelHoursBefore === 0
            || ($starts !== null && $terms->fullRefundUntil !== null && $terms->fullRefundUntil >= $starts)
            || $terms->refundPercentAfter >= 100;
        if ($untilStart) {
            return 'Cancel any time before it starts for a full refund.';
        }
        $line = 'Cancel up to '.self::span($terms->cancelHoursBefore).' before for a full refund.';
        if ($terms->refundPercentAfter > 0) {
            $line .= ' After that, '.self::share($terms->refundPercentAfter).' is given back.';
        }

        return $line;
    }

    /**
     * What canceling now gives back, said before the press.
     *
     * @param  CalendarTerms  $terms  The event's terms.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  bool  $paid  Whether the registration has anything to pay; a free one gives nothing back.
     */
    public static function givenBack(CalendarTerms $terms, \DateTimeImmutable $now, bool $paid): string
    {
        if (! $paid) {
            return 'Your seat is let go for someone else. There is nothing to give back.';
        }
        if ($terms->fullRefundUntil === null || $now < $terms->fullRefundUntil || $terms->refundPercentAfter >= 100) {
            return 'Your seat is let go, and everything you paid is given back to your card.';
        }
        if ($terms->refundPercentAfter <= 0) {
            return 'Your seat is let go. It is too close to the start for anything to be given back.';
        }

        return 'Your seat is let go, and '.self::share($terms->refundPercentAfter).' of what you paid is given back to your card.';
    }

    /**
     * Some hours as a sentence says them: "a day", "two days", "an hour", "36 hours".
     *
     * @param  int  $hours  The hours, more than none.
     */
    private static function span(int $hours): string
    {
        if ($hours % self::DAY === 0) {
            $days = intdiv($hours, self::DAY);

            return $days === 1 ? 'a day' : (self::NUMBERS[$days] ?? (string) $days).' days';
        }

        return $hours === 1 ? 'an hour' : (self::NUMBERS[$hours] ?? (string) $hours).' hours';
    }

    /**
     * A share as a sentence says it: "half", or "25%".
     *
     * @param  int  $percent  The share, 1 to 99.
     */
    private static function share(int $percent): string
    {
        return $percent === 50 ? 'half' : $percent.'%';
    }
}
