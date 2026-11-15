<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\SignInRefusal;
use App\Support\SignIn\TokenGrant;

/**
 * The server's token address, which the contract's `x-signInPages` names and which is not an operation
 * of the API (docs/design.md API-14, API-15): where the frontend exchanges a one-time code and renews a
 * token, with its client id and secret. The frontend never sends a browser to the authorization address:
 * it signs people in on its own pages and is given the code by an operation (D199).
 */
interface AuthorizationServer
{
    /**
     * Exchange a one-time code for the person's token (API-14).
     *
     * @param  string  $code  The code the server gave.
     * @param  string  $verifier  The sign-in's secret, whose challenge the code was asked with.
     * @param  string  $redirectUri  The same return address the code was asked for.
     * @return TokenGrant|SignInRefusal Refused when the token address says the code or the client is not
     *                                  good, OverLimit when its limit holds the call back, Unavailable
     *                                  for anything else.
     */
    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): TokenGrant|SignInRefusal;

    /**
     * Renew a token with its renewal value (API-15).
     *
     * @param  string  $refreshToken  The renewal value.
     * @return TokenGrant|SignInRefusal Refused when the token address says the value or the client is not
     *                                  good, which ends the sign-in; OverLimit when its limit holds the
     *                                  call back and Unavailable for anything else, each of which ends nothing.
     */
    public function renew(#[\SensitiveParameter] string $refreshToken): TokenGrant|SignInRefusal;
}
