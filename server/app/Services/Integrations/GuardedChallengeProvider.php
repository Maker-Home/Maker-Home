<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeProvider;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * A challenge provider as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard.
 */
final readonly class GuardedChallengeProvider implements ChallengeProvider
{
    /**
     * @param  ProviderGuard  $guard  The boundary.
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  ChallengeProvider  $inner  The provider itself.
     */
    public function __construct(
        private ProviderGuard $guard,
        private InstalledProvider $provider,
        private ChallengeProvider $inner,
    ) {}

    /**
     * The provider's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->provider, 'challengeProvider.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Issue a challenge, guarded.
     *
     * @param  ChallengeRequest  $request  The form and the caller.
     */
    #[\Override]
    public function issue(ChallengeRequest $request): Challenge|Refusal
    {
        return $this->guard->refuseActing($this->provider, 'challengeProvider.issue') ?? $this->guard->call($this->provider, 'challengeProvider.issue', fn (): Challenge|Refusal => $this->inner->issue($request), static fn (mixed $answer): bool => $answer instanceof Challenge);
    }

    /**
     * Judge an answer, guarded.
     *
     * @param  ChallengeAnswer  $answer  The answer.
     */
    #[\Override]
    public function verify(ChallengeAnswer $answer): ChallengeVerdict|Refusal
    {
        return $this->guard->call($this->provider, 'challengeProvider.verify', fn (): ChallengeVerdict|Refusal => $this->inner->verify($answer), static fn (mixed $verdict): bool => $verdict instanceof ChallengeVerdict);
    }
}
