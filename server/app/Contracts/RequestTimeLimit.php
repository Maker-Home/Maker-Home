<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Stops a request that runs too long (docs/design.md SEC-48), so one caller cannot hold a server process.
 */
interface RequestTimeLimit
{
    /**
     * Allow the rest of this request no more than some seconds.
     *
     * @param  int  $seconds  The most seconds the request may still run, at least one.
     */
    public function limitTo(int $seconds): void;
}
