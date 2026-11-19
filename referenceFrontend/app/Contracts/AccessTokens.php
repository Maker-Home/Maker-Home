<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\SignInRefusal;

/**
 * The signed-in person's token as the API transport needs it: current, renewed when due, and renewed
 * again, or the sign-in ended, when the API does not take it. Only the token address's refusal of the
 * renewal value ends a sign-in (docs/design.md SEC-21, API-17): the API's `noCredential` is also its
 * answer to the frontend's own key refused, which is the frontend's fault and ends nobody's.
 */
interface AccessTokens
{
    /**
     * The token to send, renewed first when it is due.
     *
     * @return string|SignInRefusal|null The token; Unavailable while a person is signed in and no token
     *                                   can be sent now (it has ended and its renewal cannot be made now),
     *                                   so the call is answered as unavailable without being made;
     *                                   Refused when the sign-in ended earlier in this request (a renewal
     *                                   refused, the person's own session ended, a sign-out), so the call
     *                                   is not made as nobody; null when nobody is signed in through this
     *                                   browser.
     */
    public function current(): string|SignInRefusal|null;

    /**
     * The token held now, as it is, for a call no person asked for (a part of a page reading itself
     * again): never renewed, so such a call never keeps a sign-in going (SEC-21).
     *
     * @return string|SignInRefusal|null The token while it can still be sent; Unavailable once it has run
     *                                   out; Refused when the sign-in ended earlier in this request; null
     *                                   when nobody is signed in through this browser.
     */
    public function held(): string|SignInRefusal|null;

    /**
     * The API answered a call made with the token as though no credential was sent: the token has ended
     * on the server's side, or the frontend's own key was refused. A renewal is asked for, once a request.
     *
     * @return string|SignInRefusal The new token, to make the call again with; Refused when the token
     *                              address refused the renewal value, which ended the sign-in here;
     *                              Unavailable or OverLimit when nothing can be said now, which ends
     *                              nothing.
     */
    public function notTaken(): string|SignInRefusal;

    /**
     * End the sign-in here: the person's own sign-in session was ended through this browser.
     */
    public function refused(): void;
}
