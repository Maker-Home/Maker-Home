<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RequestTimeLimit;

/**
 * The time limit of a request handled inside a console process, which is a test run: the limit would
 * hold the whole run, so the process keeps its own.
 */
final readonly class NoRequestTimeLimit implements RequestTimeLimit
{
    /**
     * Leave the process's limit as it is.
     *
     * @param  int  $seconds  The most seconds.
     */
    #[\Override]
    public function limitTo(int $seconds): void {}
}
