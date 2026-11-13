<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * The system's random source (docs/design.md SEC-10, API-15).
 *
 * Every id that leaves the server, every token and every nonce comes from here, so a test can make them
 * repeatable. The production source is cryptographically secure.
 */
interface RandomSource
{
    /**
     * Random bytes.
     *
     * @param  int  $length  How many bytes, at least one.
     * @return string Binary string of exactly that length.
     */
    public function bytes(int $length): string;

    /**
     * A random integer in a closed range, every value equally likely.
     *
     * @param  int  $minimum  The smallest value that may come back.
     * @param  int  $maximum  The largest value that may come back; not below the minimum.
     */
    public function integer(int $minimum, int $maximum): int;
}
