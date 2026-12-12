<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Database\BulkEndResult;
use Carbon\CarbonImmutable;

/**
 * Sign-in sessions (docs/design.md SEC-21, API-15, SSO-13, D177): the one place a session is made,
 * proven, used, ended and judged live. The sign-in pages call it once they have proven the person; the
 * caller identifier and Passport's guards call it to find a live session; the command that signs
 * everyone out calls it once.
 *
 * Every write runs in one transaction, joined to the caller's when one is open, and needs somebody known
 * to be acting (AUD-1). Ending a session ends every token, renewal value and one-time code issued under
 * it at once: Passport's guard refuses them at the next call, though a token's signature is still good.
 */
interface SignInSessionRepository
{
    /**
     * Make a browser's sign-in session for a person who has just proven a factor on the sign-in pages.
     *
     * @param  Person  $person  The person, who stands.
     * @param  SignInFactor  $factor  The factor proven.
     * @param  string  $device  A few words naming the device and browser.
     * @param  string  $address  The caller's address, as the caller-address function gave it.
     */
    public function start(Person $person, SignInFactor $factor, string $device, string $address): SignInSession;

    /**
     * Record that a factor was proven again in a session, now.
     *
     * @param  SignInSession  $session  A browser's live session.
     * @param  SignInFactor  $factor  The factor.
     *
     * @throws \LogicException For a personal token's session, where no factor is ever proven.
     */
    public function verifyFactor(SignInSession $session, SignInFactor $factor): SignInSession;

    /**
     * A live session by its public id, with its person loaded; null for an id of the wrong shape, one
     * never given, or a session that is not live.
     *
     * @param  string  $publicId  The id as it arrived: a token's subject, or what the session guard kept.
     */
    public function findLive(string $publicId): ?SignInSession;

    /**
     * A session by its public id, live or not; null for an id of the wrong shape or one never given.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?SignInSession;

    /**
     * A session by its row key, live or not, as a record that refers to it holds it; null when none.
     *
     * @param  int  $rowKey  The row key.
     */
    public function findByRowKey(int $rowKey): ?SignInSession;

    /**
     * Which of some people have signed in at least once at the sign-in pages: their row keys, each once. A
     * link's session, a hand-over and a personal token are no sign-in of their own (MEM-2, D273).
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    public function listEverSignedIn(array $personKeys): array;

    /**
     * Whether a session is live now: not ended, not idle past the setting, not past its greatest age or
     * a personal token's end, its person neither suspended nor merged into another, and made after the
     * latest suspension of its person began.
     *
     * @param  SignInSession  $session  The session.
     */
    public function isLive(SignInSession $session): bool;

    /**
     * Stamp the session as used now. A working stamp: it writes no audit entry.
     *
     * @param  SignInSession  $session  The session.
     */
    public function touch(SignInSession $session): void;

    /**
     * When the session was last used; when it was made, if it has not been used since.
     *
     * @param  SignInSession  $session  The session.
     */
    public function getLastUsedAt(SignInSession $session): CarbonImmutable;

    /**
     * Until when the person's roles count in this session (SEC-21): a set time after the second factor
     * was last proven, and a shorter set time idle; null when they do not count now.
     *
     * @param  SignInSession  $session  The session.
     */
    public function getRolePowersUntil(SignInSession $session): ?CarbonImmutable;

    /**
     * Lapse a person's role powers now in every browser's session of theirs that is live, as though the
     * time since their second factor was last proven there had run out: the powers come back only with a
     * second factor proven after this moment (SEC-21). A working stamp: it writes no audit entry. It is
     * for a developer's machine and the browser stage, and it refuses anywhere else, whoever calls it.
     *
     * @param  Person  $person  The person.
     * @return int How many sessions.
     *
     * @throws \LogicException Outside a developer's machine and a test run, with nothing changed.
     */
    public function expireRolePowers(Person $person): int;

    /**
     * End one session and every token under it. A session already ended is left as it is.
     *
     * @param  SignInSession  $session  The session.
     * @param  SignInSessionEnd  $reason  Why.
     */
    public function end(SignInSession $session, SignInSessionEnd $reason): void;

    /**
     * End every browser's session of a person, but for one kept, and none of their personal tokens
     * (SEC-21, D177).
     *
     * @param  Person  $person  The person.
     * @param  SignInSessionEnd  $reason  Why.
     * @param  ?SignInSession  $except  A session to keep, such as the one a change of password was made in.
     * @param  ?\DateTimeInterface  $madeBy  End only the sessions made at or before this moment, such as
     *                                       when the change that ends them happened; null for all.
     * @return int How many ended.
     */
    public function endPersonBrowserSessions(Person $person, SignInSessionEnd $reason, ?SignInSession $except = null, ?\DateTimeInterface $madeBy = null): int;

    /**
     * End every session of a person, their personal tokens included, as a suspension does (MEM-10).
     *
     * @param  Person  $person  The person.
     * @param  SignInSessionEnd  $reason  Why.
     * @param  ?\DateTimeInterface  $madeBy  End only the sessions made at or before this moment, such as
     *                                       when the suspension was announced; null for all.
     * @return int How many ended.
     */
    public function endPersonSessions(Person $person, SignInSessionEnd $reason, ?\DateTimeInterface $madeBy = null): int;

    /**
     * Revoke every token, renewal value and one-time code there is (SEC-29, D177): the step of the command
     * that signs everyone out that follows ending the sessions.
     *
     * @return int How many were revoked.
     */
    public function revokeAllTokens(): int;

    /**
     * One pass of the command that signs everyone out over every session not ended, run out or not,
     * personal tokens included (SEC-29, D177): each is ended a chunk at a time, with the tokens, renewal
     * values and codes issued under it. A session the database refuses does not stop the rest, and is
     * named in the result.
     *
     * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run, not tried again.
     * @return BulkEndResult How many sessions ended, and each one refused.
     */
    public function endAllSessions(array $skip = []): BulkEndResult;
}
