<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\RecurrenceFrequency;
use App\Services\Sessions\SessionDays;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use RRule\RRule;

/**
 * The calendar standard's rule of a recurrence (EVT-15; RFC 5545 section 3.3.10), the one
 * class that names the library which reads it and gives its dates.
 *
 * A recurrence is kept as the standard's own text: a `DTSTART` line with the organization's zone and the
 * local start, and an `RRULE` line with `FREQ`, `INTERVAL` above 1, `BYDAY`, `BYMONTHDAY`, and `COUNT` or
 * `UNTIL` or neither, in that order, joined by CRLF. `UNTIL` is the last second of the end day where the organization
 * is, in UTC, as the standard asks beside a start with a zone. The week starts on Monday, the standard's
 * default, so `WKST` is never written.
 *
 * The organization offers these patterns and no others, and this class holds a recurrence to them before
 * the library reads it: daily and yearly with no day named; weekly on one to seven weekdays that include
 * the start's; monthly on the start's day of the month, or on its numbered weekday, first to fourth, or
 * the last where it is the last such weekday of its month; every 1 to 99 of them; ending after 2 to 367
 * sessions counting the first, or on a day after the start's, or never. One repeat makes at most 366 sessions;
 * of a recurrence that never ends, those through a day the caller gives, the rest made later as that day
 * moves on.
 *
 * The library is handed the start in the organization's zone, by the `TZID` of the text, and works out
 * each occurrence there, so an occurrence keeps the start's time of day where the organization is across
 * a change of the clocks. Only the local day of each occurrence is taken from it: the caller moves each
 * session by whole days on the organization's calendar ({@see SessionDays::movedByDays()}).
 */
final class RecurrenceRule
{
    /** The most sessions one repeat makes, a year of days, the session repeated not counted. */
    public const int MOST_EVENTS = 366;

    /** The most of them between two sessions. */
    public const int MOST_INTERVAL = 99;

    /** The fewest sessions a count holds, the session repeated among them. */
    public const int FEWEST_COUNT = 2;

    /** The weekdays' codes, Monday first, as the standard writes them. */
    public const array WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** The line end of the standard's text. */
    private const string LINE_END = "\r\n";

    /** How the start is written. */
    private const string LOCAL_MOMENT = 'Ymd\THis';

    /** The parts of the rule the organization offers. */
    private const array PARTS = ['DTSTART', 'FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY', 'COUNT', 'UNTIL'];

    /** A numbered weekday of a monthly repeat: first to fourth, or the last. */
    private const string NUMBERED_WEEKDAY = '/^(-1|[1-4])(MO|TU|WE|TH|FR|SA|SU)$/';

    /** The numbered weekdays' words, first to fourth. */
    private const array ORDINALS = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth'];

    /**
     * The faults of a recurrence's shape that need no session: which days each frequency names, in what
     * form, and that no more than one end is given: one with neither never ends. The request and {@see days()}
     * both hold a recurrence to it.
     *
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  list<string>  $byDay  The weekdays named, as sent.
     * @param  list<int>  $byMonthDay  The days of the month named, as sent.
     * @param  bool  $hasCount  Whether a count is given.
     * @param  bool  $hasUntil  Whether an end day is given.
     * @return array<string, string> The words for each field at fault, by its key as the request writes it (`recurrence`, `recurrence.byDay`); empty for none.
     */
    public static function shapeFaults(RecurrenceFrequency $frequency, array $byDay, array $byMonthDay, bool $hasCount, bool $hasUntil): array
    {
        $faults = [];
        if ($hasCount && $hasUntil) {
            $faults['recurrence.until'] = 'Give a number of events or an end day, not both.';
        }
        $plain = array_values(array_filter($byDay, static fn (string $code): bool => in_array($code, self::WEEKDAYS, true)));
        switch ($frequency) {
            case RecurrenceFrequency::Daily:
            case RecurrenceFrequency::Yearly:
                if ($byDay !== []) {
                    $faults['recurrence.byDay'] = 'A daily or yearly repeat names no weekday.';
                }
                if ($byMonthDay !== []) {
                    $faults['recurrence.byMonthDay'] = 'A daily or yearly repeat names no day of the month.';
                }
                break;
            case RecurrenceFrequency::Weekly:
                if (count($plain) !== count($byDay) || count(array_unique($byDay)) !== count($byDay)) {
                    $faults['recurrence.byDay'] = 'Name each weekday once, with no number.';
                }
                if ($byMonthDay !== []) {
                    $faults['recurrence.byMonthDay'] = 'A weekly repeat names no day of the month.';
                }
                break;
            case RecurrenceFrequency::Monthly:
                if (($byDay === []) === ($byMonthDay === [])) {
                    $faults[$byDay === [] ? 'recurrence.byMonthDay' : 'recurrence.byDay'] = 'A monthly repeat names a day of the month or a numbered weekday, one of the two.';
                } elseif ($byDay !== [] && (count($byDay) !== 1 || preg_match(self::NUMBERED_WEEKDAY, $byDay[0]) !== 1)) {
                    $faults['recurrence.byDay'] = 'Name one numbered weekday.';
                } elseif ($byMonthDay !== [] && count($byMonthDay) !== 1) {
                    $faults['recurrence.byMonthDay'] = 'Name one day of the month.';
                }
                break;
        }

        return $faults;
    }

    /**
     * The local day of each session a recurrence makes after its start, in order, through its end; for one that
     * never ends, through a day, at most {@see MOST_EVENTS}, the nearest first, and none where its next day
     * is later.
     *
     * @param  Recurrence  $recurrence  The recurrence, from the start of the session repeated.
     * @param  ?string  $through  The last day made of a recurrence that never ends, `Y-m-d` where the organization is; null for one that ends.
     * @return list<string>|Refusal Each day, `Y-m-d` where the organization is; a refusal with code
     *                              `invalidArgument` naming the field of `recurrence` at fault: a shape the
     *                              organization does not offer, a day that is not the start's, an end day
     *                              not after the start's or before the next session, or more sessions than a
     *                              repeat makes.
     *
     * @throws \LogicException For a recurrence that never ends given no last day.
     */
    public static function days(Recurrence $recurrence, ?string $through = null): array|Refusal
    {
        $fault = self::fault($recurrence);
        if ($fault !== null) {
            return $fault;
        }
        if ($recurrence->count === null && $recurrence->until === null) {
            return self::daysBetween($recurrence, $recurrence->start->format('Y-m-d'), $through ?? throw new \LogicException('A recurrence that never ends is made through a day.'), self::MOST_EVENTS);
        }
        try {
            $occurrences = new RRule(self::text($recurrence))->getOccurrences(self::MOST_EVENTS + 2);
        } catch (\InvalidArgumentException) {
            // The library's words are never answered: they may quote what was sent.
            return StandardRefusals::invalidArgument(['recurrence' => 'This repeat can\'t be made: change how it repeats.']);
        }
        $days = [];
        foreach ($occurrences as $occurrence) {
            if (! $occurrence instanceof \DateTimeInterface) {
                throw new \LogicException('The rule gave an occurrence that is not a moment.');
            }
            $days[] = $occurrence->format('Y-m-d');
        }
        if (($days[0] ?? null) !== $recurrence->start->format('Y-m-d')) {
            throw new \LogicException('A recurrence held to the start does not begin on it.');
        }
        array_shift($days);
        $end = $recurrence->count === null ? 'until' : 'count';
        if (count($days) > self::MOST_EVENTS) {
            return StandardRefusals::invalidArgument(["recurrence.{$end}" => 'A repeat makes at most '.self::MOST_EVENTS.' events: end it sooner.']);
        }
        if ($days === []) {
            return StandardRefusals::invalidArgument(['recurrence.until' => 'The repeat ends before its next event: end it later.']);
        }

        return $days;
    }

    /**
     * The standard's text of a recurrence, as it is kept.
     *
     * @param  Recurrence  $recurrence  The recurrence.
     */
    public static function text(Recurrence $recurrence): string
    {
        $parts = ['FREQ='.strtoupper($recurrence->frequency->value)];
        if ($recurrence->interval > 1) {
            $parts[] = 'INTERVAL='.$recurrence->interval;
        }
        if ($recurrence->byDay !== []) {
            $parts[] = 'BYDAY='.implode(',', self::inWeekOrder($recurrence->byDay));
        }
        if ($recurrence->byMonthDay !== []) {
            $parts[] = 'BYMONTHDAY='.implode(',', $recurrence->byMonthDay);
        }
        if ($recurrence->count !== null) {
            $parts[] = 'COUNT='.$recurrence->count;
        } elseif ($recurrence->until !== null) {
            $zone = $recurrence->start->getTimezone();
            $lastSecond = new \DateTimeImmutable($recurrence->until.' 23:59:59', $zone);
            $parts[] = 'UNTIL='.$lastSecond->setTimezone(new \DateTimeZone('UTC'))->format(self::LOCAL_MOMENT).'Z';
        }

        return 'DTSTART;TZID='.$recurrence->start->getTimezone()->getName().':'.$recurrence->start->format(self::LOCAL_MOMENT)
            .self::LINE_END.'RRULE:'.implode(';', $parts);
    }

    /**
     * A kept recurrence, read back from its text by the library.
     *
     * @param  string  $text  The text, as {@see text()} wrote it.
     *
     * @throws \LogicException For any text this class did not write: another part, another order, another
     *                         form, or a pattern the organization does not offer.
     */
    public static function fromText(string $text): Recurrence
    {
        try {
            $parts = new RRule($text)->getRule();
        } catch (\InvalidArgumentException $exception) {
            throw new \LogicException('A kept recurrence is not a rule the library reads.', 0, $exception);
        }
        foreach ($parts as $part => $value) {
            if ($value !== null && ! in_array($part, self::PARTS, true) && ! ($part === 'WKST' && $value === 'MO')) {
                throw new \LogicException('A kept recurrence holds a part the organization does not offer.');
            }
        }
        $start = $parts['DTSTART'] ?? null;
        $frequency = is_string($parts['FREQ'] ?? null) ? RecurrenceFrequency::tryFrom(strtolower($parts['FREQ'])) : null;
        if (! $start instanceof \DateTimeInterface || $frequency === null) {
            throw new \LogicException('A kept recurrence has no start or no frequency the organization offers.');
        }
        $start = \DateTimeImmutable::createFromInterface($start);
        $until = $parts['UNTIL'] ?? null;
        $recurrence = new Recurrence(
            $frequency,
            (int) ($parts['INTERVAL'] ?? 1),
            self::listOf($parts['BYDAY'] ?? null),
            array_map('intval', self::listOf($parts['BYMONTHDAY'] ?? null)),
            isset($parts['COUNT']) ? (int) $parts['COUNT'] : null,
            $until instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($until)->setTimezone($start->getTimezone())->format('Y-m-d') : null,
            $start,
        );
        if (self::text($recurrence) !== $text || self::fault($recurrence, true) !== null) {
            throw new \LogicException('A kept recurrence is not one this class wrote.');
        }

        return $recurrence;
    }

    /**
     * A kept recurrence ended on a day, by `UNTIL` in place of any end it had, for a cancel that ends its run
     * there. A day before the start's is the start's own: the rule then holds its first session alone, which
     * it always holds.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  string  $day  The last day it holds, `Y-m-d` where the organization is.
     */
    public static function endingOn(Recurrence $recurrence, string $day): Recurrence
    {
        $startDay = $recurrence->start->format('Y-m-d');

        return new Recurrence($recurrence->frequency, $recurrence->interval, $recurrence->byDay, $recurrence->byMonthDay, null, max($day, $startDay), $recurrence->start);
    }

    /**
     * The last day a kept recurrence holds a session on: its end day, or the day of the last session its count
     * gives; null for one with no end.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @return ?string The day, `Y-m-d` where the organization is.
     */
    public static function lastDay(Recurrence $recurrence): ?string
    {
        if ($recurrence->until !== null) {
            return $recurrence->until;
        }
        if ($recurrence->count === null) {
            return null;
        }
        $last = null;
        foreach (new RRule(self::text($recurrence))->getOccurrences($recurrence->count) as $occurrence) {
            if (! $occurrence instanceof \DateTimeInterface) {
                throw new \LogicException('The rule gave an occurrence that is not a moment.');
            }
            $last = $occurrence->format('Y-m-d');
        }

        return $last;
    }

    /**
     * The local days a kept recurrence gives after one day, through another, at most so many, the nearest
     * first: the next sessions of one that never ends.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  string  $after  The day after which the days are given, `Y-m-d` where the organization is.
     * @param  string  $through  The last day given, `Y-m-d` there.
     * @param  int  $most  How many days at most.
     * @return list<string> Each day, `Y-m-d` there; empty where none falls between.
     */
    public static function daysBetween(Recurrence $recurrence, string $after, string $through, int $most): array
    {
        if ($through <= $after || $most < 1) {
            return [];
        }
        $zone = $recurrence->start->getTimezone();
        $from = new \DateTimeImmutable($after, $zone)->add(new \DateInterval('P1D'));
        $until = new \DateTimeImmutable($through.' 23:59:59', $zone);
        $days = [];
        foreach (new RRule(self::text($recurrence))->getOccurrencesBetween($from, $until, $most) as $occurrence) {
            if (! $occurrence instanceof \DateTimeInterface) {
                throw new \LogicException('The rule gave an occurrence that is not a moment.');
            }
            $days[] = $occurrence->format('Y-m-d');
        }

        return $days;
    }

    /**
     * Of the local days a kept recurrence gives, the one nearest a day, the earlier of two as near; the day
     * itself where the recurrence gives it: the date a session moved by hand off its date stands for.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  string  $day  The day, `Y-m-d` where the organization is.
     * @return ?string The day, `Y-m-d` there; null where the recurrence gives none on either side.
     */
    public static function nearestDay(Recurrence $recurrence, string $day): ?string
    {
        $zone = $recurrence->start->getTimezone();
        $rule = new RRule(self::text($recurrence));
        $before = $rule->getOccurrencesBefore(new \DateTimeImmutable($day.' 23:59:59', $zone), true, 1)[0] ?? null;
        $after = $rule->getOccurrencesAfter(new \DateTimeImmutable($day, $zone), true, 1)[0] ?? null;
        $days = [];
        foreach ([$before, $after] as $occurrence) {
            if ($occurrence instanceof \DateTimeInterface) {
                $days[] = $occurrence->format('Y-m-d');
            }
        }
        if ($days === []) {
            return null;
        }
        $at = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
        usort($days, static fn (string $one, string $other): int => [(int) $at->diff(new \DateTimeImmutable($one, new \DateTimeZone('UTC')))->days, $one] <=> [(int) $at->diff(new \DateTimeImmutable($other, new \DateTimeZone('UTC')))->days, $other]);

        return $days[0];
    }

    /**
     * The local day a kept recurrence gives last before a day.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  string  $day  The day, `Y-m-d` where the organization is.
     * @return ?string The day, `Y-m-d` there; null where the recurrence gives none before it.
     */
    public static function dayBefore(Recurrence $recurrence, string $day): ?string
    {
        $occurrence = new RRule(self::text($recurrence))->getOccurrencesBefore(new \DateTimeImmutable($day, $recurrence->start->getTimezone()), false, 1)[0] ?? null;

        return $occurrence instanceof \DateTimeInterface ? $occurrence->format('Y-m-d') : null;
    }

    /**
     * Each local day a kept recurrence gives, its start's first, through its end: at most the most sessions one
     * repeat makes and two more, or, where a last day is given, every day through that day, however many, so
     * a run with no end that has stood for years is read whole.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  ?string  $through  The last day to give, `Y-m-d`; null for the most one repeat makes.
     * @return list<string> Each day, `Y-m-d` where the organization is.
     */
    public static function occurrences(Recurrence $recurrence, ?string $through = null): array
    {
        $rule = new RRule(self::text($recurrence));
        $days = [];
        foreach ($through === null ? $rule->getOccurrences(self::MOST_EVENTS + 2) : $rule as $occurrence) {
            if (! $occurrence instanceof \DateTimeInterface) {
                throw new \LogicException('The rule gave an occurrence that is not a moment.');
            }
            $day = $occurrence->format('Y-m-d');
            if ($through !== null && $day > $through) {
                break;
            }
            $days[] = $day;
        }

        return $days;
    }

    /**
     * A kept recurrence started again from the new start of one of its sessions, moved with those after
     * it, as the usual calendars make the sessions of a series from a moved one on a series of their own: the
     * start is the new one, the caller's to put on the pattern moved; a weekly one's weekdays each move on by
     * the days moved, modulo seven; a monthly one by date takes the new day of the month, and by weekday
     * the new day's weekday and its place in the month, the last where the old day was the last and the new one is too; a daily
     * or a yearly one keeps only the new start. A count becomes the number of sessions from the moved one on,
     * and an end day moves by the days moved, no earlier than the new start's; a count of one is the new
     * start's own day as the end.
     *
     * @param  Recurrence  $recurrence  The recurrence as it is kept.
     * @param  \DateTimeImmutable  $start  The new start, as the organization's clock shows it, in the organization's time zone.
     * @param  int  $days  How many days the start moved, on the organization's calendar; negative for earlier.
     * @param  int  $sessions  How many sessions the run holds from the moved one on, that one among them; at least one.
     * @return Recurrence|Refusal A refusal with code `invalidArgument` naming the field of `recurrence` at fault, where
     *                            the new day cannot be said in the patterns the organization offers.
     */
    public static function movedTo(Recurrence $recurrence, \DateTimeImmutable $start, int $days, int $sessions): Recurrence|Refusal
    {
        $weekday = self::WEEKDAYS[(int) $start->format('N') - 1];
        $day = (int) $start->format('j');
        $byDay = [];
        $byMonthDay = [];
        if ($recurrence->frequency === RecurrenceFrequency::Weekly) {
            $shift = (($days % 7) + 7) % 7;
            foreach ($recurrence->byDay as $code) {
                $byDay[] = self::WEEKDAYS[((int) array_search($code, self::WEEKDAYS, true) + $shift) % 7];
            }
        } elseif ($recurrence->frequency === RecurrenceFrequency::Monthly && $recurrence->byMonthDay !== []) {
            $byMonthDay = [$day];
        } elseif ($recurrence->frequency === RecurrenceFrequency::Monthly) {
            $ordinal = intdiv($day - 1, 7) + 1;
            $last = $day + 7 > (int) $start->format('t');
            $wasLast = str_starts_with($recurrence->byDay[0] ?? '', '-1');
            $byDay = [($last && ($wasLast || $ordinal > 4) ? '-1' : (string) $ordinal).$weekday];
        }
        $startDay = $start->format('Y-m-d');
        $count = $recurrence->count === null ? null : $sessions;
        $until = $recurrence->until === null ? null : max(new \DateTimeImmutable($recurrence->until, new \DateTimeZone('UTC'))->modify(sprintf('%+d days', $days))->format('Y-m-d'), $startDay);
        if ($count !== null && $count < self::FEWEST_COUNT) {
            [$count, $until] = [null, $startDay];
        }
        $moved = new Recurrence($recurrence->frequency, $recurrence->interval, $byDay, $byMonthDay, $count, $until, $start);

        return self::fault($moved, true) ?? $moved;
    }

    /**
     * Whether a recurrence is one the organization offers from its start; the refusal where it is not.
     *
     * @param  Recurrence  $recurrence  The recurrence.
     * @param  bool  $kept  Whether it is one kept on a run, which a cancel may have ended on its start's own day.
     * @return ?Refusal A refusal with code `invalidArgument` naming the field of `recurrence` at fault; null where it is offered.
     */
    private static function fault(Recurrence $recurrence, bool $kept = false): ?Refusal
    {
        $faults = self::shapeFaults($recurrence->frequency, $recurrence->byDay, $recurrence->byMonthDay, $recurrence->count !== null, $recurrence->until !== null);
        if ($faults !== []) {
            return StandardRefusals::invalidArgument($faults);
        }
        if ($recurrence->interval < 1 || $recurrence->interval > self::MOST_INTERVAL) {
            return StandardRefusals::invalidArgument(['recurrence.interval' => 'Repeat every 1 to '.self::MOST_INTERVAL.'.']);
        }
        if ($recurrence->count !== null && ($recurrence->count < self::FEWEST_COUNT || $recurrence->count > self::MOST_EVENTS + 1)) {
            return StandardRefusals::invalidArgument(['recurrence.count' => 'A repeat makes at most '.self::MOST_EVENTS.' events: end it sooner.']);
        }
        $start = $recurrence->start;
        if ($recurrence->until !== null && ($kept ? $recurrence->until < $start->format('Y-m-d') : $recurrence->until <= $start->format('Y-m-d'))) {
            return StandardRefusals::invalidArgument(['recurrence.until' => 'The repeat ends after the event\'s own day.']);
        }
        $weekday = self::WEEKDAYS[(int) $start->format('N') - 1];
        $dayName = $start->format('l');
        $day = (int) $start->format('j');
        if ($recurrence->frequency === RecurrenceFrequency::Weekly && ! in_array($weekday, $recurrence->byDay, true)) {
            return StandardRefusals::invalidArgument(['recurrence.byDay' => "The days include the event's own day, {$dayName}."]);
        }
        if ($recurrence->frequency === RecurrenceFrequency::Monthly && $recurrence->byMonthDay !== [] && $recurrence->byMonthDay !== [$day]) {
            return StandardRefusals::invalidArgument(['recurrence.byMonthDay' => 'The day of the month is the event\'s own, the '.$start->format('jS').'.']);
        }
        if ($recurrence->frequency === RecurrenceFrequency::Monthly && $recurrence->byDay !== []) {
            $ordinal = intdiv($day - 1, 7) + 1;
            $last = $day + 7 > (int) $start->format('t');
            $allowed = array_merge($ordinal <= 4 ? [$ordinal.$weekday] : [], $last ? ['-1'.$weekday] : []);
            if (! in_array($recurrence->byDay[0], $allowed, true)) {
                $words = $ordinal <= 4 ? 'the '.self::ORDINALS[$ordinal]." {$dayName}" : '';
                $words .= ($ordinal <= 4 && $last ? ' or ' : '').($last ? "the last {$dayName}" : '');

                return StandardRefusals::invalidArgument(['recurrence.byDay' => "The day is the event's own: {$words} of the month."]);
            }
        }

        return null;
    }

    /**
     * Weekdays in the week's order, Monday first; a numbered weekday stays as it is.
     *
     * @param  list<string>  $codes  The codes.
     * @return list<string>
     */
    private static function inWeekOrder(array $codes): array
    {
        usort($codes, static fn (string $one, string $other): int => (array_search(substr($one, -2), self::WEEKDAYS, true) ?: 0) <=> (array_search(substr($other, -2), self::WEEKDAYS, true) ?: 0));

        return $codes;
    }

    /**
     * A part of the rule as the library gives it back, as a list of its values.
     *
     * @param  string|array<array-key, mixed>|null  $value  The part as the library holds it: a comma-separated string or a list of its values, or null where it is not set.
     * @return list<string>
     */
    private static function listOf(string|array|null $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            return array_values(array_map(static fn (mixed $one): string => is_scalar($one) ? (string) $one : '', $value));
        }

        return explode(',', $value);
    }
}
