<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * The days a line pays for: a term of a membership or a service, or the part of one (docs/design.md
 * PAY-33, PAY-42). Both days are in the organization's time zone, `Y-m-d`, and both are included.
 */
final readonly class LineTerm
{
    /**
     * @param  string  $startsOn  The first day paid for, `Y-m-d`.
     * @param  string  $endsOn  The last day paid for, `Y-m-d`, on or after the first.
     *
     * @throws \InvalidArgumentException When a day is not `Y-m-d` or the last is before the first.
     */
    public function __construct(
        public string $startsOn,
        public string $endsOn,
    ) {
        foreach ([$startsOn, $endsOn] as $day) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
                throw new \InvalidArgumentException("A term's day is Y-m-d: {$day}.");
            }
        }
        if ($endsOn < $startsOn) {
            throw new \InvalidArgumentException("A term ends on or after its first day: {$startsOn} to {$endsOn}.");
        }
    }
}
