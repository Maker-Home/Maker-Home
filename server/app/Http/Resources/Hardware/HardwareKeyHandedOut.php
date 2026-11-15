<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * The key a piece of hardware is given for the set-up code it handed in (docs/design.md R586, API-22):
 * the one answer that ever carries it, and only the hardware is given it.
 */
final readonly class HardwareKeyHandedOut
{
    /**
     * @param  string  $key  The hardware's key, which it sends in `MH-Integration-Key` from now on. At least 128 random bits, behind a fixed prefix and the public id. Shown this once and never again: a key the hardware had before is revoked.
     * @param  Hardware  $hardware  The hardware, as it now stands.
     */
    public function __construct(
        #[\SensitiveParameter] public string $key,
        public Hardware $hardware,
    ) {}
}
