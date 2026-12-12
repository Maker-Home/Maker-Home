<?php

declare(strict_types=1);

namespace App\Contracts\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Refusal;
use App\Support\SecondFactor\PasskeyCeremony;

/**
 * Checking a person's second factor on the sign-in pages (docs/design.md SEC-2, SEC-7, SEC-21, D117):
 * what the person can prove with, the challenge a passkey answers, and the three checks. A check that
 * succeeds records on the sign-in session which factor was proven, and now; that is what gives a role's
 * powers their two timers (SEC-21) and what a reauthentication is given with (SEC-59).
 *
 * A code is good once: a code from an authenticator app that was accepted is refused if it comes again,
 * and a recovery code is used up. Every answer is counted against the person it is meant for before it
 * is checked, and the count is cleared when it is right, so guesses at one account slow down wherever
 * they come from and guesses sent together each take their own place in the count: past a few wrong
 * answers in a day each one makes the next wait, from a minute to an hour, and while a wait runs every
 * answer is refused unchecked (R97, R98). A sign-in session in which the second factor was proven
 * already counts for itself. The code, the secret and the recovery codes are never logged and never in
 * an answer.
 *
 * The count, a code's use and a challenge's use must hold whatever the caller does next, so a check runs
 * outside any transaction and throws inside one: its caller checks first and opens its own transaction
 * afterwards. A code accepted stays used, and an answer stays counted, whatever the caller then does.
 *
 * A check is made in a browser's live sign-in session, for a reauthentication or a change, or for a sign-in
 * its first factor has begun and no session yet holds: then it is made for the person, records nothing,
 * and the step after the first factor starts the session with both factors in the same transaction
 * ({@see SecondFactorStep::finishSignIn()}). Every check needs somebody known to
 * be acting: the person, on the sign-in pages.
 *
 * A passkey belongs to the address it was made at, a first-party frontend's or the server's own, and a
 * check offers, challenges and accepts only the passkeys of the address of the request in hand (R274).
 * Whether a person has a second factor still counts every passkey, so a person whose only passkeys
 * belong elsewhere is offered a recovery code and told where their passkey works, and is never let
 * through on one factor.
 */
interface SecondFactorChecks
{
    /**
     * The ways the person can prove a second factor now, in the order a page offers them: a passkey only
     * where one belongs to the request's address, and a recovery code wherever the person has a factor
     * and an unused code. None when no factor is set up, and none for a person whose only factors are
     * passkeys of another address and who has no recovery code left.
     *
     * @param  Person  $person  The person.
     * @return list<SecondFactorType>
     */
    public function listFactors(Person $person): array;

    /**
     * Whether the person has a passkey and none that belongs to the request's address: their passkey
     * works on the sign-in pages at another address, and a page says so.
     *
     * @param  Person  $person  The person.
     */
    public function hasPasskeysElsewhere(Person $person): bool;

    /**
     * Make the challenge the person's passkey answers, which allows their passkeys of the request's
     * address alone. The page keeps what the server keeps for the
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
     * @return true|Refusal A refusal with code `invalidArgument` naming `code` for a wrong code, one already
     *                      used, or a person with no authenticator app; `overLimit`, with the time left,
     *                      while a wait runs after too many wrong answers; `noCredential` for a session
     *                      that is not live.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function checkCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal;

    /**
     * Check a passkey's answer to a challenge {@see beginPasskeyCheck()} made.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, of the person proving; or the
     *                                        person, for a sign-in no session holds yet.
     * @param  string  $challenge  What the server keeps of the challenge, as it was made.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return true|Refusal A refusal with code `invalidArgument` naming `passkey` for an answer that does not
     *                      verify, a challenge not made here for this person as a check, used already or
     *                      past its time, or a passkey that is not the person's or belongs to another
     *                      address; `overLimit` and
     *                      `noCredential` as for a code.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function checkPasskey(SignInSession|Person $prover, string $challenge, #[\SensitiveParameter] string $answer): true|Refusal;

    /**
     * Check a recovery code, and use it up.
     *
     * @param  SignInSession|Person  $prover  The browser's live session, of the person proving; or the
     *                                        person, for a sign-in no session holds yet.
     * @param  string  $code  The code as typed; spaces, dashes and case do not matter.
     * @return true|Refusal A refusal with code `invalidArgument` naming `recoveryCode` for a code that is
     *                      wrong or used, or for a person with no second factor set up; `overLimit` and
     *                      `noCredential` as for a code.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function checkRecoveryCode(SignInSession|Person $prover, #[\SensitiveParameter] string $code): true|Refusal;
}
