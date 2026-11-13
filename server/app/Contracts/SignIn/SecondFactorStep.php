<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;

/**
 * The step after the first factor (docs/design.md SEC-2, SEC-59, API-13, D117): a person who has a
 * second factor gives it before their sign-in counts as signed in, and gives it for a fresh proof.
 *
 * The sign-in pages ask it once a password or an emailed link has proven the person. It answers either
 * that no step is needed, and the pages finish the sign-in themselves with the one factor, or the
 * address on the sign-in pages to send the browser to, where the second factor is given. It is asked the
 * same before a fresh proof is recorded, and before a signed-in person changes their password or sign-in
 * address on the security page. The pages that take the second factor call {@see finishSignIn()} or
 * {@see finishProof()} once it is proven. A binding never lets a person who has a second factor through
 * on one factor: where it cannot check one, it sends the browser to a page that says so and finishes
 * nothing.
 */
interface SecondFactorStep
{
    /**
     * Where to send the browser for a sign-in in progress; null when the person has no second factor.
     *
     * @param  SignInInProgress  $signIn  Who has proven their first factor, and with what.
     */
    public function forSignIn(SignInInProgress $signIn): ?string;

    /**
     * Where to send the browser for a fresh proof by a person; null when they have no second factor, so
     * a password or a new emailed link proves them.
     *
     * @param  FreshProof  $proof  The proof asked for, waiting to be given.
     */
    public function forProof(FreshProof $proof): ?string;

    /**
     * Where to send the browser before a signed-in person changes their password or their sign-in address
     * on the security page; null when they have no second factor, so the password they typed proves them.
     * The pages make no such change while this names a page.
     *
     * @param  SignInSession  $session  The browser's live sign-in session.
     */
    public function forChange(SignInSession $session): ?string;

    /**
     * Finish a sign-in in progress once the second factor is proven: the browser's sign-in session,
     * started with the first factor and proven with the second.
     *
     * @param  SignInInProgress  $signIn  The sign-in the first factor began.
     * @param  SignInFactor  $secondFactor  The second factor proven, an authenticator code or a passkey.
     * @param  string  $device  A few words naming the device and browser.
     * @param  string  $address  The caller's address, as the caller-address function gave it.
     * @return SignInSession|Refusal A refusal with code `unavailable` when no second factor can be
     *                               checked here, so nothing is finished.
     */
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): SignInSession|Refusal;

    /**
     * Record a fresh proof once the second factor is proven.
     *
     * @param  FreshProof  $proof  The proof asked for, waiting to be given.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @return FreshProof|Refusal A refusal with code `unavailable` when no second factor can be checked
     *                            here, so no proof is recorded.
     */
    public function finishProof(FreshProof $proof, SignInFactor $secondFactor): FreshProof|Refusal;
}
