<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Reauthentications (docs/design.md SEC-59, API-13, API-14): asked for through the API, given on the sign-in
 * pages, and read and used up by the API layer through {@see ReauthenticationVerifier}.
 *
 * A reauthentication is asked for one operation and the records its path names, on the sign-in session of the
 * token the call is made with. A token whose scope cannot give a reauthentication never has one, and a live personal
 * token stands for one (API-18).
 */
interface ReauthenticationRepository
{
    /**
     * Ask for a reauthentication, inside the asking operation's transaction.
     *
     * A reauthentication asked with no return address, and so with no state, is one a first-party frontend asks for
     * its own dialog: it is given only through the operations such a frontend calls, and the server's
     * reauthentication pages answer it as a link that does not work. Asked again on the same session for the same
     * operation and records while one such reauthentication still waits, it answers that reauthentication, with its id and its
     * time, and makes no other.
     *
     * @param  CurrentAccessToken  $token  The token the call is made with.
     * @param  string  $operationId  The operation the reauthentication is for.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  ?string  $returnAddress  Where the sign-in pages send the browser back; null for none.
     * @param  ?string  $state  The client's value, sent back with the browser; null exactly when the address is.
     * @return Reauthentication|Refusal A refusal with code `noReauthenticationAsked` when the operation asks none,
     *                                  `returnAddressRefused` when the token's client did not register the
     *                                  address exactly, or `invalidArgument` naming `pathParameters` when they are
     *                                  not exactly that operation's.
     *
     * @throws \LogicException For a state with no address, or an address with no state.
     */
    public function request(CurrentAccessToken $token, string $operationId, array $pathParameters, ?string $returnAddress = null, ?string $state = null): Reauthentication|Refusal;

    /**
     * A reauthentication asked for and not yet given, still within its time, on a live session that is the one the
     * browser is signed in to: what the sign-in page that gives it opens. Null otherwise, for a reauthentication of
     * another session alike.
     *
     * @param  string  $publicId  The reauthentication's id, as the page's address carries it.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     */
    public function findPendingForBrowser(string $publicId, SignInSession $browser): ?Reauthentication;

    /**
     * A reauthentication asked for and not yet given, still within its time, on a live session, whatever session
     * the browser is signed in to: so the page can send a browser that is not signed in to that session
     * back to the client to sign in again (SEC-59, R91). It gives nothing: only {@see findPendingForBrowser()} and
     * {@see grant()} name the browser's session, and only they lead to a reauthentication.
     *
     * @param  string  $publicId  The reauthentication's id, as the page's address carries it.
     */
    public function findPending(string $publicId): ?Reauthentication;

    /**
     * Record that the person has proven again, now, for a reauthentication asked for.
     *
     * @param  Reauthentication  $reauthentication  A reauthentication {@see findPendingForBrowser()} answered.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     * @param  SignInFactor  $factor  What they proved with.
     * @return Reauthentication|Refusal The reauthentication, given; a refusal with code `notFound` when, read again under
     *                                  its lock, it no longer waits on that browser's session, and
     *                                  `secondFactorNeeded` when the person has a second factor set up and
     *                                  proved with something else, but on a development machine, where the
     *                                  second factor is stood in for (OPS-37).
     */
    public function grant(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $factor): Reauthentication|Refusal;

    /**
     * The address on the sign-in pages where a reauthentication is given.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication asked for.
     */
    public function getReauthenticationUrl(Reauthentication $reauthentication): string;
}
