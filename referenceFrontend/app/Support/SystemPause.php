<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Pause;

/**
 * A wait of the process itself, through PHP's `usleep()`.
 */
final readonly class SystemPause implements Pause
{
    /**
     * Wait.
     *
     * @param  int  $milliseconds  How long, at least one.
     *
     * @throws \ValueError When the wait is below one millisecond.
     */
    #[\Override]
    public function for(int $milliseconds): void
    {
        if ($milliseconds < 1) {
            throw new \ValueError('A wait is at least one millisecond.');
        }
        usleep($milliseconds * 1000);
    }
}
