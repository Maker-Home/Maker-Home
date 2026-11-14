<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Contracts\SignInPages\RecoveryStamps;

/**
 * Recovery stamps a test sets by hand, in place of the records (docs/design.md SEC-20): an address with
 * none set has the empty stamp.
 */
final class SetRecoveryStamps implements RecoveryStamps
{
    /** @var array<string, string> Each address's stamp, by the address in lower case. */
    public array $stamps = [];

    /**
     * The stamp set for an address.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function stampFor(string $address): string
    {
        return $this->stamps[mb_strtolower(trim($address))] ?? '';
    }
}
