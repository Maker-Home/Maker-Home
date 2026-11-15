<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;

/**
 * The engine of an authenticator app's codes, reading the moment from the clock the test is given in place
 * of the machine's own: a test binds it for the server's checker and makes its own codes with it, so a
 * code drawn for a time step is checked against that same step however slowly the run goes, while the
 * window the server accepts is the library's own, unchanged. Once the test's time is frozen, the step
 * moves only when the test moves the time.
 */
final class ClockedAppCodes extends Google2FA
{
    /**
     * @param  ClockInterface  $clock  The test's clock, which follows the test's time.
     */
    public function __construct(private readonly ClockInterface $clock) {}

    /**
     * The time step now, by the test's clock: its seconds divided by the length of a step.
     */
    #[\Override]
    public function getTimestamp(): int
    {
        return intdiv($this->clock->now()->getTimestamp(), $this->getKeyRegeneration());
    }
}
