<?php

declare(strict_types=1);

namespace App\Support\Hours;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SessionRequests\Weekday;
use App\Support\Refusal;

/**
 * A week's hours (docs/design.md ACC-16): the periods a plan or an area is open in, {@see MOST} at most, in
 * the order of the week from Monday, then by the time each opens. No two periods of one day overlap; one
 * that closes at `12:00` and one that opens at `12:00` touch and do not. None at all is every hour. It is a
 * value: it works out nothing about a moment.
 */
final readonly class WeeklyHours
{
    /** The most periods a plan's or an area's hours hold: three a day. */
    public const int MOST = 21;

    /** The input field the periods are sent in, which a refusal names with each period's place in it. */
    public const string FIELD = 'hours';

    /**
     * @param  list<WeeklyPeriod>  $periods  The periods, in order.
     */
    private function __construct(private array $periods) {}

    /**
     * No periods: every hour.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Hours read from what was stored, which was checked when it was set.
     *
     * @param  list<WeeklyPeriod>  $periods  The periods, in any order.
     */
    public static function of(array $periods): self
    {
        usort($periods, self::compare(...));

        return new self($periods);
    }

    /**
     * Check periods as sent: each time as `HH:MM`, each period closing after it opens, no two of one day
     * overlapping, and {@see MOST} at most.
     *
     * @param  list<array{dayOfWeek: Weekday, opens: string, closes: string}>  $sent  The periods, in the order sent.
     * @param  string  $field  The input field they were sent in.
     * @return self|Refusal The hours, or a refusal with code `invalidArgument` naming the field at fault as
     *                      `<field>.<its place>.opens` or `.closes`, or the field itself for too many.
     */
    public static function check(array $sent, string $field = self::FIELD): self|Refusal
    {
        if (count($sent) > self::MOST) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give at most '.self::MOST.' periods.', 'More than '.self::MOST.' periods were sent.', [$field => 'At most '.self::MOST.' periods.']);
        }
        $places = [];
        foreach ($sent as $place => $given) {
            $opens = WeeklyPeriod::minuteOf($given['opens']);
            if ($opens === null || $opens >= WeeklyPeriod::MINUTES_A_DAY) {
                return self::badTime("{$field}.{$place}.opens", '00:00', '23:59');
            }
            $closes = WeeklyPeriod::minuteOf($given['closes']);
            if ($closes === null || $closes === 0) {
                return self::badTime("{$field}.{$place}.closes", '00:01', '24:00');
            }
            if ($closes <= $opens) {
                return new Refusal(RefusalCode::InvalidArgument, 'A period has to close after it opens.', "{$field}.{$place} closes at {$given['closes']}, not after it opens at {$given['opens']}.", ["{$field}.{$place}.closes" => 'Give a time after it opens.']);
            }
            $places[] = ['place' => $place, 'period' => new WeeklyPeriod($given['dayOfWeek'], $opens, $closes)];
        }
        usort($places, static fn (array $one, array $other): int => self::compare($one['period'], $other['period']));
        $before = null;
        foreach ($places as ['place' => $place, 'period' => $period]) {
            if ($before !== null && $before->dayOfWeek === $period->dayOfWeek && $period->opensMinute < $before->closesMinute) {
                $day = ucfirst($period->dayOfWeek->value);

                return new Refusal(RefusalCode::InvalidArgument, "Two periods on {$day} overlap. Make one close before the next opens.", "{$field}.{$place} opens at {$period->opens()}, before a period of the same day that closes at {$before->closes()}.", ["{$field}.{$place}.opens" => 'This overlaps another period of the day.']);
            }
            $before = $period;
        }

        return new self(array_column($places, 'period'));
    }

    /**
     * The periods, in the order of the week from Monday, then by the time each opens.
     *
     * @return list<WeeklyPeriod>
     */
    public function all(): array
    {
        return $this->periods;
    }

    /**
     * Whether it holds no period, which is every hour.
     */
    public function isEmpty(): bool
    {
        return $this->periods === [];
    }

    /**
     * The order of two periods: by the day, from Monday, then by the time each opens.
     *
     * @param  WeeklyPeriod  $one  One.
     * @param  WeeklyPeriod  $other  The other.
     */
    private static function compare(WeeklyPeriod $one, WeeklyPeriod $other): int
    {
        return [array_search($one->dayOfWeek, Weekday::cases(), true), $one->opensMinute] <=> [array_search($other->dayOfWeek, Weekday::cases(), true), $other->opensMinute];
    }

    /**
     * The refusal of a time not of the form `HH:MM`, or not one a period may open or close at.
     *
     * @param  string  $at  The field at fault.
     * @param  string  $earliest  The earliest time it takes.
     * @param  string  $latest  The latest time it takes.
     */
    private static function badTime(string $at, string $earliest, string $latest): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, "Give the time as HH:MM, from {$earliest} to {$latest}.", "{$at} is not a time as HH:MM from {$earliest} to {$latest}.", [$at => "A time from {$earliest} to {$latest}, such as 09:00."]);
    }
}
