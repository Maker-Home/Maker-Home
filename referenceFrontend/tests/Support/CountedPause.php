<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\Pause;

/**
 * A pause that does not wait, and counts how long it was asked to.
 */
final class CountedPause implements Pause
{
    /** @var list<int> Each wait asked for, in milliseconds, in order. */
    public array $asked = [];

    /**
     * Count the wait, and return at once.
     *
     * @param  int  $milliseconds  How long.
     */
    #[\Override]
    public function for(int $milliseconds): void
    {
        $this->asked[] = $milliseconds;
    }
}
