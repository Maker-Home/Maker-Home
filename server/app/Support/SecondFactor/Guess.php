<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

/**
 * One second-factor answer, counted before it is checked (docs/design.md SEC-20, R97, R98): what it is
 * counted against, so a right answer clears that count and no other.
 */
final readonly class Guess
{
    /**
     * @param  string  $subject  What the count is kept for: a person, or a sign-in session in which the
     *                           second factor was already proven.
     */
    public function __construct(public string $subject) {}
}
