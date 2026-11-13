<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A clock that stands still where a test puts it, and moves only when told.
 */
final class FixedClock implements ClockInterface
{
    /**
     * @param  CarbonImmutable  $moment  Where the clock stands.
     */
    public function __construct(private CarbonImmutable $moment) {}

    /**
     * Where the clock stands.
     */
    #[\Override]
    public function now(): CarbonImmutable
    {
        return $this->moment;
    }

    /**
     * Move the clock on.
     *
     * @param  int  $seconds  How far.
     */
    public function advance(int $seconds): void
    {
        $this->moment = $this->moment->addSeconds($seconds);
    }
}
