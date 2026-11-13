<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use Psr\Clock\ClockInterface;

/**
 * A clock that moves only when told to, for the provider's tests, which run without the application.
 */
final class SteppingClock implements ClockInterface
{
    /**
     * @param  \DateTimeImmutable  $at  The moment it shows.
     */
    public function __construct(private \DateTimeImmutable $at) {}

    /**
     * The moment it shows.
     */
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->at;
    }

    /**
     * Move it on.
     *
     * @param  int  $microseconds  How far.
     */
    public function advance(int $microseconds): void
    {
        $this->at = $this->at->modify(sprintf('+%d microseconds', $microseconds));
    }
}
