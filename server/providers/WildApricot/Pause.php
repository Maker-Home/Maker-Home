<?php

declare(strict_types=1);

namespace Providers\WildApricot;

/**
 * Waits between the calls to the account's API, so the provider keeps the limits the vendor documents on
 * requests a minute. A test gives one that only records the waits.
 */
class Pause
{
    /**
     * Wait.
     *
     * @param  int  $microseconds  How long, in microseconds; nothing for none or less.
     */
    public function wait(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }
}
