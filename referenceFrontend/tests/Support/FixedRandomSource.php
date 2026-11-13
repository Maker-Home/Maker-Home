<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\RandomSource;

/**
 * A random source a test can predict: each call answers the next byte of a counter, so two calls never
 * answer the same bytes and a test can work out what was made.
 */
final class FixedRandomSource implements RandomSource
{
    private int $counter = 0;

    /**
     * The next bytes: the counter's next values, one a byte.
     *
     * @param  int  $length  How many bytes.
     */
    #[\Override]
    public function bytes(int $length): string
    {
        $bytes = '';
        for ($index = 0; $index < $length; $index++) {
            $bytes .= chr($this->counter++ & 0xFF);
        }

        return $bytes;
    }
}
