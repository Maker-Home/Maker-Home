<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Registrations\WalkInCode;

/**
 * A walk-in code just made (docs/design.md EVT-40), with its secret, which is shown this once and
 * kept nowhere.
 */
final readonly class MadeWalkInCode
{
    /**
     * @param  WalkInCode  $code  The code.
     * @param  string  $secret  Its secret, 256 random bits.
     */
    public function __construct(
        public WalkInCode $code,
        #[\SensitiveParameter] public string $secret,
    ) {}
}
