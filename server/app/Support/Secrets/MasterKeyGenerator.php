<?php

declare(strict_types=1);

namespace App\Support\Secrets;

use App\Contracts\RandomSource;

/**
 * Makes a new master key from the system's random source, for `mh config generate-key`.
 *
 * Needs no key of its own, so it works on a machine that has none yet.
 */
final readonly class MasterKeyGenerator
{
    /**
     * @param  RandomSource  $random  Where the 32 bytes come from.
     */
    public function __construct(private RandomSource $random) {}

    /**
     * A new key.
     *
     * @param  int  $version  The version to give it: 1 for a new system, one more than the current key's
     *                        when replacing it.
     *
     * @throws \InvalidArgumentException When the version is below 1.
     */
    public function generate(int $version): MasterKey
    {
        return new MasterKey($version, $this->random->bytes(MasterKey::BYTES));
    }
}
