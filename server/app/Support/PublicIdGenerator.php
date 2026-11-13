<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\RandomSource;

/**
 * Makes new public ids from the system's random source.
 */
final readonly class PublicIdGenerator
{
    /**
     * @param  RandomSource  $random  Where the 128 bits come from.
     */
    public function __construct(private RandomSource $random) {}

    /**
     * A new id.
     */
    public function next(): PublicId
    {
        return PublicId::fromBits($this->random->bytes(16));
    }
}
