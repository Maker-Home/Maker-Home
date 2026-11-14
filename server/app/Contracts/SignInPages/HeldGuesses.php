<?php

declare(strict_types=1);

namespace App\Contracts\SignInPages;

use App\Services\SignInPages\HeldGuessEvents;

/**
 * Where a password guess held unchecked is written (docs/design.md SEC-28, SEC-63): a security event of
 * the sign-in class, so the watch sees a flood of guesses at one address. {@see HeldGuessEvents} writes
 * it to the security events.
 */
interface HeldGuesses
{
    /**
     * Count one guess held.
     *
     * @param  string  $subject  What it was held for, as words that name no address and no secret.
     * @param  \DateTimeInterface  $endsAt  When the wait that held it ends.
     */
    public function held(string $subject, \DateTimeInterface $endsAt): void;
}
