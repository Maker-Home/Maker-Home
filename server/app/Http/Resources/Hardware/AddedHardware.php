<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * A piece of hardware just added, with its first set-up code (docs/design.md D38, R586).
 */
final readonly class AddedHardware
{
    /**
     * @param  Hardware  $hardware  The piece, not set up yet.
     * @param  HardwareSetUp  $setUp  The code the hardware hands in for its key. Shown this once and never again.
     */
    public function __construct(
        public Hardware $hardware,
        public HardwareSetUp $setUp,
    ) {}
}
