<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\RandomSource;

/**
 * PHP's cryptographically secure random source.
 */
final class SystemRandomSource implements RandomSource
{
    /**
     * Random bytes from the operating system's secure source.
     *
     * @param  int  $length  How many bytes, at least one.
     * @return string Binary string of exactly that length.
     *
     * @throws \ValueError When the length is below one.
     */
    #[\Override]
    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \ValueError('The length must be at least one.');
        }

        return random_bytes($length);
    }

    /**
     * A uniformly random integer in a closed range.
     *
     * @param  int  $minimum  The smallest value that may come back.
     * @param  int  $maximum  The largest value that may come back.
     *
     * @throws \ValueError When the maximum is below the minimum.
     */
    #[\Override]
    public function integer(int $minimum, int $maximum): int
    {
        if ($maximum < $minimum) {
            throw new \ValueError('The maximum is below the minimum.');
        }

        return random_int($minimum, $maximum);
    }
}
