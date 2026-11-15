<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * A demonstration a piece of hardware is in (docs/design.md R576, D240): a name, of the shape a layout's
 * name has ({@see Screen::isName()}), and the moment it ends by itself. The server keeps the name and
 * does not know what it stands for: the hardware plays it. While it lasts, every access check from its
 * key is refused. From its end on it is none, read from the end and the clock, with
 * nothing written.
 */
final readonly class Demonstration
{
    /** The furthest ahead a demonstration's end is set, in minutes: a day. */
    public const int MOST_MINUTES = 1440;

    /**
     * @param  string  $name  What the hardware plays.
     * @param  \DateTimeImmutable  $endsAt  When it ends by itself.
     *
     * @throws \InvalidArgumentException When the name is not of the shape a layout's name has.
     */
    public function __construct(
        public string $name,
        public \DateTimeImmutable $endsAt,
    ) {
        if (! Screen::isName($name)) {
            throw new \InvalidArgumentException('A demonstration\'s name is of the shape a layout\'s name has.');
        }
    }

    /**
     * Whether it still lasts at a moment: its end is still to come.
     *
     * @param  \DateTimeInterface  $now  The moment.
     */
    public function lastsAt(\DateTimeInterface $now): bool
    {
        return $this->endsAt > $now;
    }
}
