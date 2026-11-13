<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\RandomSource;

/**
 * The operating system's random source, through PHP's `random_bytes()`.
 */
final readonly class SystemRandomSource implements RandomSource
{
    /**
     * Random bytes from the operating system.
     *
     * @param  int  $length  How many bytes, at least one.
     *
     * @throws \ValueError When the length is below one.
     */
    #[\Override]
    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \ValueError('At least one random byte is asked for.');
        }

        return random_bytes($length);
    }
}
