<?php

declare(strict_types=1);

namespace App\Contracts\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyCeremony;

/**
 * Checking a person's second factor on the sign-in pages (docs/design.md SEC-2, SEC-7, SEC-21, D117):
 * what the person can prove with, the challenge a passkey answers, and the three checks. A check that
 * succeeds records on the sign-in session which factor was proven, and now; that is what gives a role's
 * powers their two timers (SEC-21) and what a fresh proof is given with (SEC-59).
 *
 * A code is good once: a code from an authenticator app that was accepted is refused if it comes again,
 * and a recovery code is used up. A wrong answer is counted against the person it was meant for, so
 * guesses at one account slow down wherever they come from; once over the limit every answer for that
 * person is refused for the rest of the minute, unchecked. The code, the secret and the recovery codes
 * are never logged and never in an answer.
 *
 * A check is made in a browser's live sign-in session, for a fresh proof or a change, or for a sign-in
 * its first factor has begun and no session yet holds: then it is made for the person, records nothing,
 * and the step after the first factor starts the session with both factors in the same transaction
 * ({@see SecondFactorStep::finishSignIn()}). Every check needs somebody known to
 * be acting: the person, on the sign-in pages.
 */
interface SecondFactorChecks
{
    /**
     * The ways the person can prove a second factor now, in the order a page offers them; none when
     * no factor is set up.
     *
     * @param  Person  $person  The person.
     * @return list<SecondFactorKind>
     */
    public function waysFor(Person $person): array;

    /**
     * Make the challenge the person's passkey answers. The page keeps what the server keeps for the
     * answer, which must come back within the passkeys' timeout, and hands the rest to the browser; a
     * challenge is good for one answer.
     *
     * @param  Person  $person  The person, whose passkeys the challenge allows.
     */
    public function beginPasskeyCheck(Person $person): PasskeyCeremony;

    /**
     * Check a code from an authenticator app.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, of the person proving; or the
     *                                        person, for a sign-in no session holds yet.
     * @param  string  $code  The code as typed.
     * @return true|Refusal A refusal with code `malformed` naming `code` for a wrong code, one already
     *                      used, or a person with no authenticator app; `overLimit` once too many wrong
     *                      answers came for the person this minute; `noCredential` for a session that is
     *                      not live.
     */
    public function checkCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal;

    /**
     * Check a passkey's answer to a challenge {@see beginPasskeyCheck()} made.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, of the person proving; or the
     *                                        person, for a sign-in no session holds yet.
     * @param  string  $challenge  What the server keeps of the challenge, as it was made.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return true|Refusal A refusal with code `malformed` naming `passkey` for an answer that does not
     *                      verify, a challenge not made here, used already or past its time, or a passkey
     *                      that is not the person's; `overLimit` and `noCredential` as for a code.
     */
    public function checkPasskey(SignInSession|Person $prover, string $challenge, string $answer): true|Refusal;

    /**
     * Check a recovery code, and use it up.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, of the person proving; or the
     *                                        person, for a sign-in no session holds yet.
     * @param  string  $code  The code as typed; spaces, dashes and case do not matter.
     * @return true|Refusal A refusal with code `malformed` naming `recoveryCode` for a code that is
     *                      wrong or used; `overLimit` and `noCredential` as for a code.
     */
    public function checkRecoveryCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal;
}
