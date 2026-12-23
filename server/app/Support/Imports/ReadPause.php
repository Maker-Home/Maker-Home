<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * Waits before an import asks its source again for a page it refused as unavailable (MIG-3), so a source
 * that is busy for a moment is given the moment.
 */
class ReadPause
{
    /**
     * Wait.
     *
     * @param  int  $seconds  How long, in seconds; nothing for none or less.
     */
    public function wait(int $seconds): void
    {
        if ($seconds > 0) {
            usleep($seconds * 1_000_000);
        }
    }
}
