<?php

declare(strict_types=1);

namespace App\Contracts\SignInPages;

use App\Services\SignInPages\NoKnownBreaches;

/**
 * Whether a password is known to have been breached (docs/design.md SEC-20): asked when a person
 * chooses a password, so one that is on a list of breached passwords is refused and never set. It is
 * asked only with a password being chosen, never with one typed to sign in, and an answer is never
 * stored. Which source fills it, a list kept on the server or a lookup elsewhere behind a provider, is
 * still to be chosen; until then {@see NoKnownBreaches} stands in, which knows none.
 */
interface BreachedPasswords
{
    /**
     * Whether the password is known to have been breached.
     *
     * @param  string  $password  The password being chosen.
     */
    public function isKnownBreached(#[\SensitiveParameter] string $password): bool;
}
