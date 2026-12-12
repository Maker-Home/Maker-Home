<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\CredentialType;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Support\Api\Caller;

/**
 * Whether a role's powers are live for a caller (docs/design.md SEC-2, SEC-21), the permissions held through
 * a role or a certification alike: the one real answer to {@see RolePowers}, read from the caller's own
 * sign-in session, and never live otherwise.
 *
 * They are live for a token a browser's session was given, where that session is live and is the
 * caller's person's, the person has a second factor set up, and the sign-in part says the two timers
 * still run ({@see SignInSessionRepository::getRolePowersUntil()}): a set time after a second factor was last proven
 * in that session, and a shorter set time idle. On a development machine a development sign-in stands
 * for the second factor, for any person, whether or not they have one set up ({@see DevelopmentSignIns},
 * OPS-37). They are live for a personal
 * token whose session is live and is the caller's person's while that person has a second factor set up
 * now, read at each call, with no timer: the token stands for the second factor, since a script cannot
 * answer a prompt (API-18), and a reset of the factor takes its powers at the next call. A key alone, a
 * link's session or a hand-over's, and a session that cannot be found have none. The answer is kept for the caller's life, one request, so the permission function's
 * several questions read the session once.
 */
final readonly class SessionRolePowers implements RolePowers
{
    /** @var \WeakMap<Caller, bool> Each caller's answer, while the caller lives. */
    private \WeakMap $results;

    /**
     * @param  SignInSessionRepository  $sessions  The caller's session and its timers.
     * @param  SecondFactorStates  $factors  Whether the person has a second factor set up.
     * @param  DevelopmentSignIns  $development  Whether a development sign-in counts.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private SecondFactorStates $factors,
        private DevelopmentSignIns $development,
    ) {
        $this->results = new \WeakMap;
    }

    /**
     * Whether the roles of the caller's person count for this caller now.
     *
     * @param  Caller  $caller  A caller who came with a person's token.
     */
    #[\Override]
    public function isLive(Caller $caller): bool
    {
        return $this->results[$caller] ??= $this->answer($caller);
    }

    /**
     * The answer, read from the session.
     *
     * @param  Caller  $caller  The caller.
     */
    private function answer(Caller $caller): bool
    {
        $personal = $caller->credential === CredentialType::PersonalToken;
        if ((! $personal && $caller->credential !== CredentialType::Token) || $caller->signInSessionId === null || $caller->personId === null) {
            return false;
        }
        $session = $this->sessions->findLive($caller->signInSessionId->value);
        if ($session === null || $session->signedInPerson()->public_id !== $caller->personId->value) {
            return false;
        }
        // A script cannot answer a prompt: a live personal token stands for the second factor while its person
        // has one set up now, and no timer runs for it (API-18).
        if ($personal) {
            return $session->isPersonalToken() && $this->factors->isSetUp($session->signedInPerson());
        }
        if (! $session->isBrowser()) {
            return false;
        }

        $proven = $this->development->counts($session) || ($this->factors->isSetUp($session->signedInPerson()) && $session->secondFactorProvenAt() !== null);

        return $proven && $this->sessions->getRolePowersUntil($session) !== null;
    }
}
