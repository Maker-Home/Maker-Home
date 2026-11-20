<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\AccessTokens;
use App\Enums\SignInRefusal;

/**
 * No person's token, for the call by which a browser is set up as hardware (setUpHardware, docs/design.md
 * HW-4, HW-13): the call is made with the frontend's key and the code alone, whoever is signed in through
 * the browser, since the server reads nothing of a person to set hardware up. Nothing the person signed in
 * holds is read, renewed or ended by it.
 */
final readonly class NoPersonToken implements AccessTokens
{
    /**
     * No token, ever.
     */
    #[\Override]
    public function current(): ?string
    {
        return null;
    }

    /**
     * No token, ever.
     */
    #[\Override]
    public function held(): ?string
    {
        return null;
    }

    /**
     * Never asked, since no token is sent; nothing is renewed.
     */
    #[\Override]
    public function notTaken(): SignInRefusal
    {
        return SignInRefusal::Refused;
    }

    /**
     * Nothing to end here: no sign-in rests on it.
     */
    #[\Override]
    public function refused(): void {}
}
