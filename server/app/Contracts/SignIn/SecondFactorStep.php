<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;

/**
 * The step after the first factor (docs/design.md SEC-2, SEC-59, API-13, D117): a person who has a
 * second factor gives it before their sign-in counts as signed in, and gives it for a reauthentication.
 *
 * The sign-in pages ask it once a password or an emailed link has proven the person. It answers either
 * that no step is needed, and the pages finish the sign-in themselves with the one factor, or the
 * address on the sign-in pages to send the browser to, where the second factor is given. It is asked the
 * same before a reauthentication is recorded, before a signed-in person changes their password, sign-in
 * address or second factors on the security page, and before a set-up or reset link sets a password:
 * where it names a page, the pages change nothing and leave the link unused. The pages that take the
 * second factor call {@see finishSignIn()} or {@see finishReauthentication()} once it is proven.
 *
 * No session is started for a sign-in until both factors are given: the second factor is checked for
 * the person, and {@see finishSignIn()} starts the browser's sign-in session with both. A reauthentication is
 * given only by the browser signed in to the session that asked for it (SEC-59, R91): the session the
 * pages' guard holds is passed to {@see finishReauthentication()}, never the reauthentication's own. A binding never lets a
 * person who has a second factor through on one factor: where it cannot check one, it sends the browser
 * to a page that says so and finishes nothing. The one exception is a development machine, where no one
 * is asked for a second factor, nor led to set one up (OPS-37): there every question of where to send
 * the browser answers null, whether or not the person has a second factor set up.
 */
interface SecondFactorStep
{
    /**
     * Where to send the browser for a sign-in in progress; null when the person has no second factor, and
     * on a development machine.
     *
     * @param  SignInInProgress  $signIn  Who has proven their first factor, and with what.
     */
    public function getSignInStep(SignInInProgress $signIn): ?string;

    /**
     * Where to send the browser for a reauthentication by a person; null when they have no second factor, and
     * on a development machine, so a password or a new emailed link proves them.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication asked for, waiting to be given.
     */
    public function getReauthenticationStep(Reauthentication $reauthentication): ?string;

    /**
     * Where to send the browser before a signed-in person changes their password, their sign-in address
     * or their second factors on the security page; null when they have no second factor, and on a
     * development machine, so the password they typed proves them, or when they have just given it in that browser for this one change, which
     * the answer uses up (SEC-59: each time). A factor given for one change lets through no other. The
     * pages make no such change while this names a page, and the page it names says what the change is.
     *
     * @param  SignInSession  $session  The browser's live sign-in session.
     * @param  string  $change  The change: the address of the form that makes it, such as
     *                          `/signIn/security/password`, with the factor's id for a removal.
     */
    public function getChangeStep(SignInSession $session, string $change): ?string;

    /**
     * Where to send the browser before a set-up or reset link it opened sets the person's password; null
     * when they have no second factor, on a development machine, or when they have given it in this browser for this link within a
     * few minutes, which {@see pullLinkReauthentication()} then answers. The pages set no password and use the link up
     * only while this names nothing, so the mailbox alone never replaces the password of a person who has
     * a second factor, but on a development machine.
     *
     * @param  SignInLink  $link  The link the browser opened, of the set-up or reset type.
     */
    public function getLinkStep(SignInLink $link): ?string;

    /**
     * The second factor given in this browser for a set-up or reset link, taken out of the browser's
     * session; null when none was given for it, or its time is past.
     *
     * @param  SignInLink  $link  The link the browser opened.
     */
    public function pullLinkReauthentication(SignInLink $link): ?SignInFactor;

    /**
     * Where to lead a person just signed in from a set-up link, before anything else: the page that sets
     * up a second factor when they hold a role or teach a class and have none, since a role's powers, and
     * what an instructor may do for their class, are live only with one (SEC-2, SEC-21, OPS-31); null
     * otherwise, and on a development machine, where the second factor is stood in for (OPS-37).
     *
     * @param  Person  $person  The person.
     */
    public function getSetUpStep(Person $person): ?string;

    /**
     * Keep where a person led to set up their first second factor goes once it is set up: the address
     * the sign-in was on its way to, for the browser's sign-in session and a few minutes, so Done on the
     * recovery codes of that set-up leads on there and nothing later does.
     *
     * @param  SignInSession  $session  The sign-in session the browser was just signed in to.
     * @param  string  $address  An address on the sign-in pages, with its query.
     */
    public function storeSetUpReturn(SignInSession $session, string $address): void;

    /**
     * Finish a sign-in in progress once the second factor is proven: the browser's sign-in session,
     * started with the first factor and proven with the second.
     *
     * @param  SignInInProgress  $signIn  The sign-in the first factor began.
     * @param  SignInFactor  $secondFactor  The second factor proven, an authenticator code or a passkey.
     * @param  string  $device  A few words naming the device and browser.
     * @param  string  $address  The caller's address, as the caller-address function gave it.
     * @return SignInSession|Refusal A refusal with code `noCredential` when the sign-in has waited past
     *                               its time or its person may no longer sign in (suspended, merged), so
     *                               nothing is started. A page that finishes inside its own transaction
     *                               rolls that transaction back on it.
     */
    public function finishSignIn(SignInInProgress $signIn, SignInFactor $secondFactor, string $device, string $address): SignInSession|Refusal;

    /**
     * Record a reauthentication once the second factor is proven in the browser signed in to the session that
     * asked for it.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication asked for, waiting to be given.
     * @param  SignInSession  $browser  The sign-in session the pages' guard holds for the browser, never
     *                                  the reauthentication's own: a reauthentication is given only where the two are one.
     * @param  SignInFactor  $secondFactor  The second factor proven.
     * @return Reauthentication|Refusal A refusal with code `notFound` when the reauthentication no longer waits or the
     *                                  browser is not signed in to its session; no reauthentication is recorded.
     */
    public function finishReauthentication(Reauthentication $reauthentication, SignInSession $browser, SignInFactor $secondFactor): Reauthentication|Refusal;
}
