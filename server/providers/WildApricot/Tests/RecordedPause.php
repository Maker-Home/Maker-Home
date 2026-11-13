<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use Providers\WildApricot\Pause;

/**
 * Waits by moving the test's clock on, and keeps every wait asked for, so a test sees the pacing without
 * waiting.
 */
final class RecordedPause extends Pause
{
    /** @var list<int> Every wait asked for, in microseconds, in order. */
    public array $waits = [];

    /**
     * @param  SteppingClock  $clock  The clock a wait moves on.
     */
    public function __construct(private readonly SteppingClock $clock) {}

    /**
     * Keep the wait and move the clock on by it.
     *
     * @param  int  $microseconds  How long.
     */
    #[\Override]
    public function wait(int $microseconds): void
    {
        $this->waits[] = $microseconds;
        $this->clock->advance(max(0, $microseconds));
    }
}
