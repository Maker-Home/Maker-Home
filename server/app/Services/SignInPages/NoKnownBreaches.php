<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignInPages\BreachedPasswords;

/**
 * The stand-in for the source of breached passwords (docs/design.md SEC-20), bound until one is
 * chosen: it knows of no breached password, so every password is judged by its length alone.
 */
final readonly class NoKnownBreaches implements BreachedPasswords
{
    /**
     * No password is known to have been breached.
     *
     * @param  string  $password  The password being chosen.
     */
    #[\Override]
    public function isKnownBreached(#[\SensitiveParameter] string $password): bool
    {
        return false;
    }
}
