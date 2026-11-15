<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Enums\EventGround\AgeLine;
use App\Services\EventGround\AgeLineCheck;

/**
 * The age lines of a course or an event (docs/design.md AGE-4): for each age band that has a line, the
 * line, keyed by the age the band starts at. A band with no line reads alone, so a course or an event
 * with no lines lets every band attend by themselves. These are only the lines as recorded: whether a
 * key starts a band as the bands are set now is {@see AgeLineCheck}'s question, asked before a line is
 * recorded.
 */
final readonly class AgeLines
{
    /**
     * @param  array<int, AgeLine>  $lines  The line of each band that has one, keyed by the age the band starts at, in whole years.
     *
     * @throws \InvalidArgumentException When a key is below zero.
     */
    public function __construct(
        private array $lines,
    ) {
        foreach (array_keys($lines) as $fromAge) {
            if ($fromAge < 0) {
                throw new \InvalidArgumentException('Age lines are keyed by the age a band starts at, which is zero or more.');
            }
        }
    }

    /**
     * The line of the band that starts at an age: alone where the band has none.
     *
     * @param  int  $fromAge  The age the band starts at, in whole years.
     */
    public function lineFor(int $fromAge): AgeLine
    {
        return $this->lines[$fromAge] ?? AgeLine::Alone;
    }

    /**
     * The lines as recorded, keyed by the age each band starts at, youngest first. A band with no line is
     * not among them.
     *
     * @return array<int, AgeLine>
     */
    public function all(): array
    {
        $lines = $this->lines;
        ksort($lines);

        return $lines;
    }
}
