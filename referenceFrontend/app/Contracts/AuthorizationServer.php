<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\SignInRefusal;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;

/**
 * The server's two OAuth 2 addresses, which the contract's `x-signInPages` names and which are not
 * operations of the API (docs/design.md API-14): the authorization address a browser is sent to, and
 * the token address the frontend exchanges a code and renews a token at, with its client id and secret.
 */
interface AuthorizationServer
{
    /**
     * The address to send the browser to, to sign in (API-14, step 1).
     *
     * @param  PendingSignIn  $pending  The sign-in: its state and the challenge of its secret.
     * @param  string  $redirectUri  The frontend's return address, exactly as the client registered it.
     */
    public function authorizationAddress(PendingSignIn $pending, string $redirectUri): string;

    /**
     * Exchange a one-time code for the person's token (API-14, step 4).
     *
     * @param  string  $code  The code the browser came back with.
     * @param  string  $verifier  The sign-in's secret.
     * @param  string  $redirectUri  The same return address the browser was sent with.
     * @return TokenGrant|SignInRefusal Refused when the token address refuses the code, Unavailable when it
     *                                  cannot be reached or does not answer with a token.
     */
    public function exchange(string $code, string $verifier, string $redirectUri): TokenGrant|SignInRefusal;

    /**
     * Renew a token with its renewal value (API-15).
     *
     * @param  string  $refreshToken  The renewal value.
     * @return TokenGrant|SignInRefusal Refused when the token address refuses the value, which ends the
     *                                  sign-in; Unavailable when it cannot be reached or does not answer
     *                                  with a token.
     */
    public function renew(string $refreshToken): TokenGrant|SignInRefusal;
}
