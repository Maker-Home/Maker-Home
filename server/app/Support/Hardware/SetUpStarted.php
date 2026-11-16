<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Models\Hardware\Hardware;

/**
 * A set-up code just made for a piece of hardware (docs/design.md R586): the one moment its text exists
 * outside the hands it is shown to.
 */
final readonly class SetUpStarted
{
    /**
     * @param  Hardware  $hardware  The hardware, saved with the code's fingerprint.
     * @param  SetUpCodeText  $code  The code, to be shown this once.
     * @param  \DateTimeImmutable  $expiresAt  When it stops working.
     */
    public function __construct(
        public Hardware $hardware,
        public SetUpCodeText $code,
        public \DateTimeImmutable $expiresAt,
    ) {}
}
