<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Services\Access\AccessDecision;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;

/**
 * Whose a scanned text is, as a session pass (ACC-4, EVT-33, SEC-10, SEC-36, LOG-3): the
 * person whose registration a pass that works is for, with the pass's row key, or nobody. A pass superseded
 * by a newer one is nobody's. It says whose the pass is and nothing more: whether its registration, its class's
 * places and its window let that person in is {@see AccessDecision}'s alone, which reads that registration
 * by the pass's row key. Every text costs one read by its fingerprint, whatever its shape. A pass may be
 * shown again and again in its window, so using it writes nothing. It writes nothing and logs nothing of
 * the text.
 */
final readonly class SessionPassResolver implements CredentialResolver
{
    /**
     * @param  SessionPasses  $passes  Finds whose a pass is.
     */
    public function __construct(private SessionPasses $passes) {}

    /**
     * The session pass a text is.
     *
     * @param  string  $presented  The text exactly as it was shown, not empty.
     * @param  \DateTimeImmutable  $at  The moment it was shown; a pass works whenever it is shown, and its window is
     *                                  the decider's.
     * @return ?ResolvedCredential Null for any text that is not a pass that works, with no reason, and the pass's row
     *                             key.
     *
     * @throws \InvalidArgumentException When the text is empty.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('An empty text is no credential.');
        }
        $holder = $this->passes->holderOf($presented);

        return $holder === null ? null : new ResolvedCredential(AccessCredentialType::SessionPass, $holder['personId'], null, $holder['sessionPassKey']);
    }

    /**
     * Use a session pass: it may be shown again and again, so nothing is claimed and nothing is told.
     *
     * @param  ResolvedCredential  $credential  The pass as resolved.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether a notice this use tells is told now. A pass tells nothing, so this changes
     *                             nothing.
     *
     * @throws \InvalidArgumentException When the credential is not a session pass.
     */
    #[\Override]
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        if ($credential->type !== AccessCredentialType::SessionPass || $credential->credentialKey === null) {
            throw new \InvalidArgumentException('Only a session pass is used here.');
        }

        return CredentialUse::used();
    }
}
