<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * The day an event's first meeting starts, where the organization is, as the repeat form words its
 * choices from it (docs/design.md EVT-15): its weekday, its day of the month, the weekday's place in the
 * month, and whether it is the last such weekday of its month. It judges nothing: the server places each
 * date by the rule sent.
 *
 * A choice of the form may fit only some days ({@see takes()}): every weekday only a day from Monday to
 * Friday, a numbered weekday only the first to the fourth, the day of the month in its place only a fifth
 * weekday, and the last such weekday only that. The same marks go to the page, so its words and its
 * choices follow a start as it is typed (public/assets/formFits.js).
 */
final readonly class RepeatStart
{
    /** A choice that fits a day from Monday to Friday. */
    public const string WORKDAY = 'workday';

    /** A choice that fits the first to the fourth such weekday of a month. */
    public const string NUMBERED = 'numbered';

    /** A choice that fits a fifth weekday, whose numbered weekday is not offered; also any day not known. */
    public const string FIFTH = 'fifth';

    /** A choice that fits the last such weekday of a month. */
    public const string LAST = 'last';

    /**
     * @param  \DateTimeImmutable  $local  The first meeting's start, in the organization's zone.
     * @param  string  $weekday  Its weekday as the standard writes it, `MO` to `SU`.
     * @param  int  $day  Its day of the month, 1 to 31.
     * @param  int  $place  Its weekday's place in the month, 1 to 5.
     * @param  bool  $last  Whether it is the last such weekday of its month.
     */
    private function __construct(
        public \DateTimeImmutable $local,
        public string $weekday,
        public int $day,
        public int $place,
        public bool $last,
    ) {}

    /**
     * The facts of a first meeting's start.
     *
     * @param  \DateTimeInterface  $start  The moment it starts.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    public static function of(\DateTimeInterface $start, \DateTimeZone $zone): self
    {
        $local = \DateTimeImmutable::createFromInterface($start)->setTimezone($zone);
        $day = (int) $local->format('j');

        return new self($local, strtoupper(substr($local->format('D'), 0, 2)), $day, intdiv($day - 1, 7) + 1, $day + 7 > (int) $local->format('t'));
    }

    /**
     * Its numbered weekday as the standard writes it, such as `2TU`: offered only where the place is
     * first to fourth, since a fifth weekday repeats only as the last.
     */
    public function numberedWeekday(): ?string
    {
        return $this->place <= 4 ? $this->place.$this->weekday : null;
    }

    /**
     * Its weekday as the last such weekday of the month, such as `-1FR`; offered only where it is.
     */
    public function lastWeekday(): ?string
    {
        return $this->last ? '-1'.$this->weekday : null;
    }

    /**
     * The day of a start as a form's field holds it, `2026-05-14T18:00`, already where the organization is.
     *
     * @param  string  $typed  What the field holds.
     * @param  \DateTimeZone  $zone  The organization's zone.
     * @return ?self Null for an empty field, or one that holds no day.
     */
    public static function typed(string $typed, \DateTimeZone $zone): ?self
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}/', $typed, $parts) !== 1) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $parts[1], $zone);

        return $day === false || $day->format('Y-m-d') !== $parts[1] ? null : self::of($day, $zone);
    }

    /**
     * Whether a choice that fits only some days fits a start: with no start known, only what fits a
     * fifth weekday and every weekday are offered, since neither needs the day to be worded.
     *
     * @param  ?self  $start  The start; null where none is known.
     * @param  ?string  $fit  One of the marks above; null for a choice that fits every day.
     */
    public static function takes(?self $start, ?string $fit): bool
    {
        return match ($fit) {
            null => true,
            self::WORKDAY => $start === null || in_array($start->weekday, EventWords::WORKDAYS, true),
            self::NUMBERED => $start?->numberedWeekday() !== null,
            self::FIFTH => $start === null || $start->numberedWeekday() === null,
            self::LAST => $start?->lastWeekday() !== null,
            default => false,
        };
    }
}
