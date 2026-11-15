<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Models\Hardware\Hardware;
use App\Support\IntegrationKeys\MadeKey;

/**
 * A key just made for a piece of hardware that handed in its set-up code (docs/design.md R586): the
 * hardware as it now stands, and the key with its text, which only the hardware is ever given.
 */
final readonly class HardwareKeyMade
{
    /**
     * @param  Hardware  $hardware  The hardware, its code used.
     * @param  MadeKey  $key  Its new key, with its text.
     */
    public function __construct(
        public Hardware $hardware,
        public MadeKey $key,
    ) {}
}
