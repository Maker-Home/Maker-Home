<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Support\SignInPages\Pause;

/**
 * A pause that keeps how long it was asked to wait and does not wait (docs/design.md SEC-20), so a test
 * of slowed answers takes no time.
 */
final class RecordingPause extends Pause
{
    /** @var list<int> Every wait asked for, in milliseconds, in order. */
    public array $waits = [];

    /**
     * Keep the wait.
     *
     * @param  int  $milliseconds  How long.
     */
    #[\Override]
    public function for(int $milliseconds): void
    {
        $this->waits[] = $milliseconds;
    }
}
