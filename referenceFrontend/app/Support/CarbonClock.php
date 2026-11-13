<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The frontend's clock: `ClockInterface` over Carbon, so a test's `travelTo()` moves it. Code takes the
 * time from the clock it is given, such as when a token is due for renewal. The moment is always UTC.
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
