<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The system's clock: `ClockInterface` over Carbon, so a test's `travelTo()` moves it.
 *
 * Code takes the time from the `ClockInterface` it is given and never asks for today's date by
 * itself, because standing, expiry and age are all derived from dates. The moment is always UTC.
 */
final class CarbonClock implements ClockInterface
{
    /**
     * The current moment, or the moment a test has travelled to.
     */
    #[\Override]
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
