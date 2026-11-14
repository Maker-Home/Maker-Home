<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\RandomSource;

/**
 * A random source that fails whenever it is asked, so a write that needs a new id, such as a security
 * event's first count, throws at that step: for the test that a new address and its event are one.
 */
final readonly class FailingRandomSource implements RandomSource
{
    /**
     * Fail.
     *
     * @param  int  $length  How many bytes were asked for.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function bytes(int $length): string
    {
        throw new \RuntimeException('The random source failed.');
    }

    /**
     * Fail.
     *
     * @param  int  $minimum  The smallest value asked for.
     * @param  int  $maximum  The largest value asked for.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function integer(int $minimum, int $maximum): int
    {
        throw new \RuntimeException('The random source failed.');
    }
}
