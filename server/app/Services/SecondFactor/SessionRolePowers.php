<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\CredentialKind;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Support\Api\Caller;

/**
 * Whether a role's powers are live for a caller (docs/design.md SEC-2, SEC-21): the one real answer to
 * {@see RolePowers}, read from the caller's own sign-in session, and never live otherwise.
 *
 * They are live only for a token a browser's session was given, where that session is live and is the
 * caller's person's, the person has a second factor set up, and the sign-in part says the two timers
 * still run ({@see SignInSessions::rolePowersUntil()}): a set time after a second factor was last proven
 * in that session, and a shorter set time idle. On a developer's machine the sample admin's development
 * sign-in stands for the second factor ({@see DevelopmentSignIns}, OPS-37). A key alone, a session of
 * any other kind than a browser's, such as a personal token's or a link's, and a session that cannot be
 * found have none. The answer is kept for the caller's life, one request, so the permission function's
 * several questions read the session once.
 */
final readonly class SessionRolePowers implements RolePowers
{
    /** @var \WeakMap<Caller, bool> Each caller's answer, while the caller lives. */
    private \WeakMap $answers;

    /**
     * @param  SignInSessions  $sessions  The caller's session and its timers.
     * @param  SecondFactorStates  $factors  Whether the person has a second factor set up.
     * @param  DevelopmentSignIns  $development  Whether a development sign-in counts.
     */
    public function __construct(
        private SignInSessions $sessions,
        private SecondFactorStates $factors,
        private DevelopmentSignIns $development,
    ) {
        $this->answers = new \WeakMap;
    }

    /**
     * Whether the roles of the caller's person count for this caller now.
     *
     * @param  Caller  $caller  A caller who came with a person's token.
     */
    #[\Override]
    public function areLive(Caller $caller): bool
    {
        return $this->answers[$caller] ??= $this->answer($caller);
    }

    /**
     * The answer, read from the session.
     *
     * @param  Caller  $caller  The caller.
     */
    private function answer(Caller $caller): bool
    {
        if ($caller->credential !== CredentialKind::Token || $caller->signInSessionId === null || $caller->personId === null) {
            return false;
        }
        $session = $this->sessions->live($caller->signInSessionId->value);
        if ($session === null || ! $session->isBrowser() || $session->signedInPerson()->public_id !== $caller->personId->value) {
            return false;
        }

        $proven = $this->development->counts($session) || ($this->factors->isSetUp($session->signedInPerson()) && $session->secondFactorProvenAt() !== null);

        return $proven && $this->sessions->rolePowersUntil($session) !== null;
    }
}
