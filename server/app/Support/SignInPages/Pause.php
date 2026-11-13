<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * Holds an answer back for a while (docs/design.md SEC-20, SEC-63): how repeated wrong passwords for
 * one address are slowed down, never locked out. A test gives one that records the wait in place of
 * waiting.
 */
class Pause
{
    /**
     * Wait.
     *
     * @param  int  $milliseconds  How long.
     */
    public function for(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
