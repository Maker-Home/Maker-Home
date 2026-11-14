<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Support\Imports\ReadPause;

/**
 * A wait before an import asks its source again that waits for nothing and keeps how long it was asked
 * to wait, so a test of a source busy for a moment takes no time.
 */
final class RecordingReadPause extends ReadPause
{
    /** @var list<int> The waits asked for, in seconds, in order. */
    public array $waits = [];

    /**
     * Keep the wait and wait for nothing.
     *
     * @param  int  $seconds  How long it was asked to wait.
     */
    #[\Override]
    public function wait(int $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
