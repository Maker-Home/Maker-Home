<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\RequestTimeLimit;

/**
 * A request time limit that stops nothing and records each limit it is given, for a test of what sets it.
 */
final class RecordingRequestTimeLimit implements RequestTimeLimit
{
    /** @var list<int> Each limit given, in seconds, in order. */
    public array $given = [];

    /**
     * Record the limit.
     *
     * @param  int  $seconds  The most seconds the request may still run.
     */
    #[\Override]
    public function limitTo(int $seconds): void
    {
        $this->given[] = $seconds;
    }
}
