<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Contracts\FreshProofVerifier;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Fresh proofs (docs/design.md SEC-59, API-13, API-14): asked for through the API, given on the sign-in
 * pages, and read and used up by the API layer through {@see FreshProofVerifier}.
 *
 * A proof is asked for one operation and the records its path names, on the sign-in session of the
 * token the call is made with. A token whose scope cannot give a proof, a personal token among them,
 * never has one.
 */
interface FreshProofs
{
    /**
     * Ask for a proof, inside the asking operation's transaction.
     *
     * A proof asked with no return address, and so with no state, is one a first-party frontend asks for
     * its own dialog: it is given only through the operations such a frontend calls, and the server's
     * proof pages answer it as a link that does not work. Asked again on the same session for the same
     * operation and records while one such proof still waits, it answers that proof, with its id and its
     * time, and makes no other.
     *
     * @param  CurrentAccessToken  $token  The token the call is made with.
     * @param  string  $operationId  The operation the proof is for.
     * @param  array<string, string>  $pathParameters  That operation's path parameters, by name.
     * @param  ?string  $returnAddress  Where the sign-in pages send the browser back; null for none.
     * @param  ?string  $state  The client's value, sent back with the browser; null exactly when the address is.
     * @return FreshProof|Refusal A refusal with code `noProofAsked` when the operation asks none,
     *                            `returnAddressRefused` when the token's client did not register the
     *                            address exactly, or `malformed` naming `pathParameters` when they are
     *                            not exactly that operation's.
     *
     * @throws \LogicException For a state with no address, or an address with no state.
     */
    public function request(CurrentAccessToken $token, string $operationId, array $pathParameters, ?string $returnAddress = null, ?string $state = null): FreshProof|Refusal;

    /**
     * A proof asked for and not yet given, still within its time, on a live session that is the one the
     * browser is signed in to: what the sign-in page that gives it opens. Null otherwise, for a proof of
     * another session alike.
     *
     * @param  string  $publicId  The proof's id, as the page's address carries it.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     */
    public function awaiting(string $publicId, SignInSession $browser): ?FreshProof;

    /**
     * A proof asked for and not yet given, still within its time, on a live session, whatever session
     * the browser is signed in to: so the page can send a browser that is not signed in to that session
     * back to the client to sign in again (SEC-59, R91). It gives nothing: only {@see awaiting()} and
     * {@see give()} name the browser's session, and only they lead to a proof.
     *
     * @param  string  $publicId  The proof's id, as the page's address carries it.
     */
    public function waiting(string $publicId): ?FreshProof;

    /**
     * Record that the person has proven again, now, for a proof asked for.
     *
     * @param  FreshProof  $proof  A proof {@see awaiting()} answered.
     * @param  SignInSession  $browser  The session the browser is signed in to at the sign-in pages.
     * @param  SignInFactor  $factor  What they proved with.
     * @return FreshProof|Refusal The proof, given; a refusal with code `notFound` when, read again under
     *                            its lock, it no longer waits on that browser's session, and
     *                            `secondFactorNeeded` when the person has a second factor set up and
     *                            proved with something else.
     */
    public function give(FreshProof $proof, SignInSession $browser, SignInFactor $factor): FreshProof|Refusal;

    /**
     * The address on the sign-in pages where a proof is given.
     *
     * @param  FreshProof  $proof  The proof asked for.
     */
    public function proofAddress(FreshProof $proof): string;
}
