<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarTerms;
use App\ApiClient\Registration;
use App\Support\Admin\MoneyAmount;

/**
 * An event's terms for canceling a registration, as the server states them (docs/design.md EVT-7), put
 * in the words a person reads: the closing line under the button ("Cancel up to two days before for a
 * full refund.", or for a seat that costs nothing "Cancel up to two days before."), and, before a person cancels, what is given back if they cancel now. Every figure is the
 * server's: the hours before the start until which everything is given back, the moment that ends
 * (`fullRefundUntil`), and the share given back after it. The event's terms are its own, which a move
 * changes nothing of; to a person who holds a registration, the moment is the one the server gives for that
 * registration, which a move puts at the start where their seat was taken before it (EVT-8). Nothing here
 * decides what is given back: canceling answers that, and its answer is what the page says afterwards.
 */
final class TermsWords
{
    /** Hours in a day. */
    private const int DAY = 24;

    /** What a sentence that gives something back ends with: what cannot go back to the method that paid becomes credit. */
    private const string CREDIT = 'What cannot go back that way is added to your credit.';

    /** Small numbers as a sentence writes them. */
    private const array NUMBERS = [2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten'];

    /**
     * The terms that hold for a registration: the event's, with the moment the full refund ends that the
     * server gives for the registration.
     *
     * @param  CalendarTerms  $terms  The event's terms.
     * @param  ?\DateTimeImmutable  $fullRefundUntil  Until when a cancel of the registration gives back everything, as the server gives it.
     */
    public static function forRegistration(CalendarTerms $terms, ?\DateTimeImmutable $fullRefundUntil): CalendarTerms
    {
        return new CalendarTerms($terms->cancelHoursBefore, $terms->refundPercentAfter, $fullRefundUntil, $terms->registrationClosesAt, $terms->registrationClosesHoursBefore);
    }

    /**
     * The closing line under the button: until when a cancel gives back everything, and the share after;
     * for a seat that costs nothing, only until when to cancel, since there is nothing to give back.
     *
     * @param  CalendarTerms  $terms  The event's terms.
     * @param  ?\DateTimeImmutable  $starts  When its first meeting starts; null where it has none.
     * @param  bool  $paid  Whether the seat has anything to pay, as the page knows its price.
     */
    public static function closingLine(CalendarTerms $terms, ?\DateTimeImmutable $starts, bool $paid): string
    {
        $untilStart = $terms->cancelHoursBefore === 0
            || ($starts !== null && $terms->fullRefundUntil !== null && $terms->fullRefundUntil >= $starts)
            || $terms->refundPercentAfter >= 100;
        if ($untilStart) {
            return $paid ? 'Cancel any time before it starts for a full refund.' : 'Cancel any time before it starts.';
        }
        if (! $paid) {
            return 'Cancel up to '.self::span($terms->cancelHoursBefore).' before.';
        }
        $line = 'Cancel up to '.self::span($terms->cancelHoursBefore).' before for a full refund.';
        if ($terms->refundPercentAfter > 0) {
            $line .= ' After that, '.self::share($terms->refundPercentAfter).' is refunded.';
        }

        return $line;
    }

    /**
     * What canceling now gives back, said before the press: of the person's own seat, or, for a seat they
     * registered and paid for another person ($whose), of that person's, with what is given back going to
     * the person who paid (docs/design.md EVT-7).
     *
     * @param  CalendarTerms  $terms  The event's terms.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  bool  $paid  Whether the registration has anything to pay; a free one gives nothing back.
     * @param  ?string  $whose  The name of the person whose seat it is, where it is not the reader's; null for their own.
     */
    public static function givenBack(CalendarTerms $terms, \DateTimeImmutable $now, bool $paid, ?string $whose = null): string
    {
        $seat = $whose === null ? 'Your seat' : $whose."'s seat";
        if (! $paid) {
            return $seat.' is released for someone else. There is nothing to refund.';
        }
        if ($terms->fullRefundUntil === null || $now < $terms->fullRefundUntil || $terms->refundPercentAfter >= 100) {
            return $seat.' is released, and everything you paid is refunded to the payment method you used. '.self::CREDIT;
        }
        if ($terms->refundPercentAfter <= 0) {
            return $seat.' is released. It is too close to the start for anything to be refunded.';
        }

        return $seat.' is released, and '.self::share($terms->refundPercentAfter).' of what you paid is refunded to the payment method you used. '.self::CREDIT;
    }

    /**
     * What a cancel keeps of the materials fee, said before the press after what it gives back (docs/design.md
     * EVT-7): "The materials fee of $12.00 is not refunded after Thursday, December 3.", or, from then on,
     * "The materials fee of $12.00 is not refunded." Every figure is the server's: the moment the
     * registration says the fee is kept from (`materialsFeeKeptFrom`), and the fee of its level as the event
     * states it. Null where the server says the fee goes back as the seat does, or the level has no fee.
     *
     * @param  Registration  $registration  The registration, as the server answered it.
     * @param  ?CalendarEvent  $event  Its event, which names its level's fee; null where it was not read.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone, the day is said in.
     */
    public static function feeKept(Registration $registration, ?CalendarEvent $event, \DateTimeImmutable $now, \DateTimeZone $zone): ?string
    {
        $from = $registration->materialsFeeKeptFrom;
        $fee = null;
        foreach ($event->pricingLevels ?? [] as $level) {
            $fee = $level->id === $registration->pricingLevel?->id ? $level->materialsFee : $fee;
        }
        if ($from === null || $fee === null || $fee->amount <= 0) {
            return null;
        }
        $words = 'The materials fee of '.MoneyAmount::shown($fee->amount, $fee->currency).' is not refunded';

        return $now >= $from ? $words.'.' : $words.' after '.\DateTimeImmutable::createFromInterface($from)->setTimezone($zone)->format('l, F j').'.';
    }

    /**
     * What a cancel gives back said before the press, with what it keeps of the materials fee after it where
     * it keeps any ({@see feeKept()}).
     *
     * @param  string  $givenBack  What it gives back, as {@see givenBack()} says it.
     * @param  ?string  $feeKept  What it keeps of the fee; null for nothing.
     */
    public static function withFee(string $givenBack, ?string $feeKept): string
    {
        return $feeKept === null ? $givenBack : $givenBack.' '.$feeKept;
    }

    /**
     * Hours before a start as a record's page and a form's hint say them, with the same span as the closing
     * line: "Five hours before", "Two days before", "A day before", and "At the start" for none.
     *
     * @param  int  $hours  The hours.
     */
    public static function hoursBefore(int $hours): string
    {
        return $hours <= 0 ? 'At the start' : ucfirst(self::span($hours)).' before';
    }

    /**
     * The share given back after the full refund ends, as a record's page says it: "Nothing", "Half",
     * "25%", "Everything".
     *
     * @param  int  $percent  The share, 0 to 100.
     */
    public static function shareAfter(int $percent): string
    {
        return match (true) {
            $percent <= 0 => 'Nothing',
            $percent >= 100 => 'Everything',
            default => ucfirst(self::share($percent)),
        };
    }

    /**
     * A term as a record states it: in its words, or "The organization's setting" where it states none.
     *
     * @param  ?int  $value  The hours or the share; null for the setting.
     * @param  \Closure(int): string  $words  How the value is said.
     */
    public static function stated(?int $value, \Closure $words): string
    {
        return $value === null ? 'The organization\'s setting' : $words($value);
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
