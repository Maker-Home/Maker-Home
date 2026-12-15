<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * Where and when each session of the sample set falls, worked out from the rows of
 * {@see SampleSetWords::SESSIONS} and a day, with no service asked: so the set can be checked before
 * anything is written, and a test can hold it to its shape.
 *
 * A row is anchored on its first weekday after the day given, and counted back and forward from there in
 * whole steps: weeks, or for a row on the last such weekday of each month, months. A row of single
 * weeks lists them. Only the sessions that start from the weeks back to the weeks ahead of the day are
 * planned. Each session is at its time of day where the organization is, across a change of
 * the clocks.
 *
 * Two sessions that would be in one area at once, before or after a move, are a clash. The session of the
 * rarer row is shifted a week, unless its row is one run of repeats; a clash that remains stops the plan,
 * naming both titles.
 */
final readonly class SessionPlan
{
    /**
     * @param  \DateTimeZone  $zone  Where the organization is.
     */
    public function __construct(private \DateTimeZone $zone) {}

    /**
     * The sessions of every row, each row's in order.
     *
     * @param  string  $today  The day the rows are anchored after, `Y-m-d`, where the organization is.
     * @param  int  $weeksBack  How many weeks before that day the first sessions fall.
     * @param  int  $weeksAhead  How many weeks after it the last sessions fall.
     * @param  array<string, array<string, mixed>>  $rows  The rows, as {@see SampleSetWords::SESSIONS} gives them.
     * @return array<string, list<PlannedSession>> By row.
     *
     * @throws \LogicException When two sessions clash in an area after the rarer was shifted.
     */
    public function plan(string $today, int $weeksBack, int $weeksAhead, array $rows = SampleSetWords::SESSIONS): array
    {
        $day = new \DateTimeImmutable($today.' 00:00', $this->zone);
        $from = $day->modify("-{$weeksBack} weeks");
        $until = $day->modify('+'.($weeksAhead * 7 + 1).' days');
        $planned = [];
        foreach ($rows as $key => $row) {
            $planned[$key] = array_values(array_filter(
                array_map(fn (int $step): PlannedSession => $this->event($key, $row, $day, $step), $this->steps($row, $day, $from, $until)),
                static fn (PlannedSession $session): bool => $session->start() >= $from && $session->start() < $until,
            ));
        }

        return $this->withoutClashes($planned, $rows);
    }

    /**
     * The anchor of a row: its first weekday after a day, or the first last such weekday of a month.
     *
     * @param  array<string, mixed>  $row  The row.
     * @param  \DateTimeImmutable  $day  The day's start.
     */
    public function anchor(array $row, \DateTimeImmutable $day): \DateTimeImmutable
    {
        $weekday = self::int($row, 'weekday');
        if (($row['every'] ?? null) === 'lastOfMonth') {
            $last = self::lastWeekday($day->modify('first day of this month'), $weekday);

            return $last > $day ? $last : self::lastWeekday($day->modify('first day of next month'), $weekday);
        }
        $ahead = ($weekday - (int) $day->format('N') + 7) % 7;

        return $day->modify('+'.($ahead === 0 ? 7 : $ahead).' days');
    }

    /**
     * The steps of a row whose sessions may fall in a span.
     *
     * @param  array<string, mixed>  $row  The row.
     * @param  \DateTimeImmutable  $day  The day the row is anchored after.
     * @param  \DateTimeImmutable  $from  The span's start.
     * @param  \DateTimeImmutable  $until  Its end.
     * @return list<int>
     */
    private function steps(array $row, \DateTimeImmutable $day, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $every = $row['every'] ?? null;
        if ($every === null) {
            /** @var list<int> $weeks */
            $weeks = $row['weeks'] ?? [];

            return $weeks;
        }
        if ($every === 'lastOfMonth') {
            $months = (int) ceil(($until->getTimestamp() - $from->getTimestamp()) / (28 * 86400)) + 1;

            return range(-$months, $months);
        }
        $weeks = (int) $every;
        $offset = self::int($row, 'offset', 0);
        $span = (int) ceil(($until->getTimestamp() - $from->getTimestamp()) / (7 * 86400)) + 1;
        $steps = [];
        for ($step = -$span; $step <= $span; $step++) {
            if ((($step - $offset) % $weeks) === 0) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /**
     * One session of a row.
     *
     * @param  string  $key  The row's key.
     * @param  array<string, mixed>  $row  The row.
     * @param  \DateTimeImmutable  $day  The day the row is anchored after.
     * @param  int  $step  Its place in the row.
     */
    private function event(string $key, array $row, \DateTimeImmutable $day, int $step): PlannedSession
    {
        $anchor = $this->anchor($row, $day);
        if (($row['every'] ?? null) === 'lastOfMonth') {
            $date = self::lastWeekday($anchor->modify('first day of this month')->modify(sprintf('%+d months', $step)), self::int($row, 'weekday'));
        } else {
            $date = $anchor->modify(sprintf('%+d weeks', $step));
        }
        [$hour, $minute] = array_map(intval(...), explode(':', (string) $row['start']));
        $minutes = self::int($row, 'minutes');
        $start = $date->setTime($hour, $minute);
        $span = [$start, $start->modify("+{$minutes} minutes")];
        $state = self::stateOf($row, $step);
        $moved = null;
        if ($state !== null && $state[0] === 'moved') {
            $by = (int) $state[2];
            $moved = [$span[0]->modify("+{$by} minutes"), $span[1]->modify("+{$by} minutes")];
        }

        return new PlannedSession($key, $step, $span, $moved);
    }

    /**
     * The plan with each clash taken out by shifting the rarer row's session a week.
     *
     * @param  array<string, list<PlannedSession>>  $planned  The sessions by row.
     * @param  array<string, array<string, mixed>>  $rows  The rows.
     * @return array<string, list<PlannedSession>>
     *
     * @throws \LogicException When a clash remains.
     */
    private function withoutClashes(array $planned, array $rows): array
    {
        for ($round = 0; $round < 20; $round++) {
            $clash = self::firstClash($planned, $rows);
            if ($clash === null) {
                return $planned;
            }
            [$first, $second] = $clash;
            $rarer = count($planned[$first->row]) <= count($planned[$second->row]) ? $first : $second;
            if (($rows[$rarer->row]['run'] ?? false) === true || $round > 10) {
                throw new \LogicException('Two sample events meet in one area: '.$rows[$first->row]['title'].' and '.$rows[$second->row]['title'].'.');
            }
            $planned[$rarer->row] = array_map(static fn (PlannedSession $session): PlannedSession => $session === $rarer ? $session->shifted(1) : $session, $planned[$rarer->row]);
        }
        throw new \LogicException('The sample events could not be placed without a clash.');
    }

    /**
     * The first two sessions that meet in one area at once, before or after a move; null for none.
     *
     * @param  array<string, list<PlannedSession>>  $planned  The sessions by row.
     * @param  array<string, array<string, mixed>>  $rows  The rows.
     * @return ?array{0: PlannedSession, 1: PlannedSession}
     */
    public static function firstClash(array $planned, array $rows): ?array
    {
        $held = [];
        foreach ($planned as $key => $sessions) {
            $area = $rows[$key]['area'] ?? null;
            if (! is_string($area)) {
                continue;
            }
            // A row's parts, each an area held from so many minutes after a session starts until so many (EVT-25).
            $parts = is_array($rows[$key]['parts'] ?? null) ? $rows[$key]['parts'] : [[$area, null, null]];
            foreach ($sessions as $session) {
                foreach ([$session->span, ...($session->movedSpan === null ? [] : [$session->movedSpan])] as $span) {
                    foreach ($parts as [$partArea, $from, $until]) {
                        $held[(string) $partArea][] = $from === null ? [$span[0], $span[1], $session] : [$span[0]->modify('+'.(int) $from.' minutes'), $span[0]->modify('+'.(int) $until.' minutes'), $session];
                    }
                }
            }
        }
        foreach ($held as $spans) {
            usort($spans, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
            $count = count($spans);
            for ($index = 0; $index < $count; $index++) {
                for ($next = $index + 1; $next < $count && $spans[$next][0] < $spans[$index][1]; $next++) {
                    if ($spans[$next][2] !== $spans[$index][2]) {
                        return [$spans[$index][2], $spans[$next][2]];
                    }
                }
            }
        }

        return null;
    }

    /**
     * The state a row gives one of its sessions; null for none.
     *
     * @param  array<string, mixed>  $row  The row.
     * @param  int  $step  The session's place in the row.
     * @return ?list<string|int>
     */
    public static function stateOf(array $row, int $step): ?array
    {
        $states = $row['states'] ?? [];
        if (! is_array($states) || ! isset($states[$step]) || ! is_array($states[$step])) {
            return null;
        }

        /** @var list<string|int> */
        return array_values($states[$step]);
    }

    /**
     * The last day of a month that falls on a weekday.
     *
     * @param  \DateTimeImmutable  $month  A day of the month.
     * @param  int  $weekday  1 for Monday to 7 for Sunday.
     */
    private static function lastWeekday(\DateTimeImmutable $month, int $weekday): \DateTimeImmutable
    {
        $last = $month->modify('last day of this month')->setTime(0, 0);

        return $last->modify('-'.(((int) $last->format('N') - $weekday + 7) % 7).' days');
    }

    /**
     * A whole number a row gives.
     *
     * @param  array<string, mixed>  $row  The row.
     * @param  string  $field  The field.
     * @param  ?int  $default  What a row without it gives; null where every row has it.
     *
     * @throws \LogicException When a row lacks a field every row has.
     */
    private static function int(array $row, string $field, ?int $default = null): int
    {
        $value = $row[$field] ?? $default;
        if (! is_int($value)) {
            throw new \LogicException("A sample event row lacks {$field}.");
        }

        return $value;
    }
}
