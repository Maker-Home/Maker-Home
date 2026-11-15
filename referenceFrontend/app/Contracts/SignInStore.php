<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\SignIn\TokenGrant;

/**
 * Where the frontend keeps a browser's sign-in: the page to go to once it is finished, and the
 * signed-in person's token and renewal value (docs/design.md API-16, SEC-19). It is the session store,
 * on the frontend's own server and encrypted; the browser holds only the cookie that names the entry.
 */
interface SignInStore
{
    /**
     * Keep the path on the frontend to go to once a sign-in is finished, replacing one kept before. It is
     * kept under the session key `signIn.returnTo`, which the pages that lead to the finish name too.
     *
     * @param  string  $path  A path on the frontend (App\Support\LocalPath).
     */
    public function keepReturnTo(string $path): void;

    /**
     * Take the path to go to once signed in, so it is used once only.
     *
     * @return ?string Null when none is kept.
     */
    public function takeReturnTo(): ?string;

    /**
     * Keep the path to go on to once a second factor is set up, for a person who holds a role and has
     * none yet. It is kept under the session key `signIn.afterSetUp`, which the set-up page reads.
     *
     * @param  string  $path  A path on the frontend.
     */
    public function keepAfterSetUp(string $path): void;

    /**
     * Note that the server answered a handle as not signed in, so a silent finish does not ask about it
     * again. Kept until the browser signs in or out, in place of one noted before.
     *
     * @param  string  $handleDigest  The handle's digest, never the handle.
     */
    public function noteHandleNotSignedIn(string $handleDigest): void;

    /**
     * The digest of the handle the server last answered as not signed in.
     *
     * @return ?string Null when none is noted.
     */
    public function handleNotSignedIn(): ?string;

    /**
     * Sign the person in: keep their token and give the browser a new session id (SEC-19).
     *
     * @param  TokenGrant  $grant  The token and its renewal value.
     */
    public function signIn(TokenGrant $grant): void;

    /**
     * Replace the token after a renewal, and keep it at once: the renewal value it replaces is spent at
     * the server, so a request that dies before its end must not leave the old one to be presented again,
     * which the server would read as copied and end the whole sign-in (API-15).
     *
     * @param  TokenGrant  $grant  The new token and renewal value.
     */
    public function renew(TokenGrant $grant): void;

    /**
     * Whether this request has already asked the token address for a renewal, so it asks once at most.
     */
    public function renewalTriedThisRequest(): bool;

    /**
     * Note that this request has asked the token address for a renewal.
     */
    public function noteRenewalTried(): void;

    /**
     * Note that a renewal was asked for and not answered (the token address could not be reached, or
     * answered something that is not a token), so the browser's next requests do not each wait for it
     * again while the token lasts. Kept with the sign-in, and forgotten when a renewal is kept.
     *
     * @param  int  $at  The moment it was asked, in seconds since the Unix epoch.
     */
    public function noteRenewalUnanswered(int $at): void;

    /**
     * When a renewal was last asked for and not answered, since the last renewal kept.
     *
     * @return ?int The moment in seconds since the Unix epoch; null when none was.
     */
    public function renewalUnansweredAt(): ?int;

    /**
     * The signed-in person's token.
     *
     * @return ?TokenGrant Null when nobody is signed in.
     */
    public function grant(): ?TokenGrant;

    /**
     * End the sign-in: forget everything kept for this browser and give it a new session id.
     */
    public function signOut(): void;

    /**
     * Whether this request has served a signed-in person: a token is held now, or one was read, kept or
     * renewed earlier in the request and the sign-in ended after (a refused renewal, or the API no
     * longer taking the token), so a page made from that person's calls is still theirs.
     */
    public function servedSignedIn(): bool;
}
