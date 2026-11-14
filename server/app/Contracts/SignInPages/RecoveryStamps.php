<?php

declare(strict_types=1);

namespace App\Contracts\SignInPages;

use App\Services\SignInPages\KnownBrowsers;

/**
 * What taking an account back changes, for the person who signs in with an address (docs/design.md
 * SEC-20, SEC-29, SEC-63, R240): when their password was last set and their latest change of sign-in
 * address, an undo among them. A browser is known to an address by a fingerprint that carries this
 * ({@see KnownBrowsers}), so a new password or an undo makes a stranger of every
 * browser that signed in before it, but the one that made it, which is noted again.
 */
interface RecoveryStamps
{
    /**
     * The stamp for an address: a text that changes when the password of the person who signs in with it
     * is set, or when their sign-in address changes; empty when it names nobody who may sign in.
     *
     * @param  string  $address  The address typed, or the person's sign-in address.
     */
    public function stampFor(string $address): string;
}
