<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * The day an event's first meeting starts, where the organization is, as the repeat form words its
 * choices from it (docs/design.md EVT-15): its weekday, its day of the month, the weekday's place in the
 * month, and whether it is the last such weekday of its month. It judges nothing: the server places each
 * date by the rule sent.
 */
final readonly class RepeatStart
{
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
}
