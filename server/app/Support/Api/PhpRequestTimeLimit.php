<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RequestTimeLimit;

/**
 * The time limit of a request served by the web server: PHP's own limit on the script, set again from
 * the moment of the call.
 */
final readonly class PhpRequestTimeLimit implements RequestTimeLimit
{
    /**
     * Limit the rest of the request.
     *
     * @param  int  $seconds  The most seconds, at least one.
     *
     * @throws \InvalidArgumentException When the seconds are below one, which PHP reads as no limit.
     */
    #[\Override]
    public function limitTo(int $seconds): void
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A time limit is at least one second.');
        }
        set_time_limit($seconds);
    }
}
