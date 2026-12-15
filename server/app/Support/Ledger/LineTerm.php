<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * The days a line pays for: a term of a membership or a service, or the part of one (docs/design.md
 * PAY-33, PAY-42). Both days are in the organization's time zone, `Y-m-d`, and both are included. A
 * membership's first term whose days wait for a program has a first day and no last day until it starts
 * (MEM-24); a line of any other type with no last day is refused where it is billed ({@see DueItem}).
 */
final readonly class LineTerm
{
    /**
     * @param  string  $startsOn  The first day paid for, `Y-m-d`.
     * @param  ?string  $endsOn  The last day paid for, `Y-m-d`, on or after the first; null for a first term
     *                           whose days are not fixed yet (MEM-24).
     *
     * @throws \InvalidArgumentException When a day is not `Y-m-d` or the last is before the first.
     */
    public function __construct(
        public string $startsOn,
        public ?string $endsOn,
    ) {
        foreach (array_filter([$startsOn, $endsOn], static fn (?string $day): bool => $day !== null) as $day) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
                throw new \InvalidArgumentException("A term's day is Y-m-d: {$day}.");
            }
        }
        if ($endsOn !== null && $endsOn < $startsOn) {
            throw new \InvalidArgumentException("A term ends on or after its first day: {$startsOn} to {$endsOn}.");
        }
    }

    /**
     * The last day paid for, where the term has one.
     *
     * @throws \LogicException For a first term whose days are not fixed yet: a caller that reads the last
     *                         day of a term it made itself, or of a renewal, always has one.
     */
    public function lastDay(): string
    {
        return $this->endsOn ?? throw new \LogicException("A term from {$this->startsOn} has no last day yet.");
    }
}
