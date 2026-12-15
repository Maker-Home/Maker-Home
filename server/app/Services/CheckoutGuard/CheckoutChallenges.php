<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Enums\Integrations\ChallengeForm;
use App\Http\Resources\Challenges\Challenge;
use App\Services\Challenges\Challenges;
use App\Support\Refusal;

/**
 * The challenge a public checkout asks (docs/design.md SEC-12, SEC-15): issued and judged for the form
 * {@see ChallengeForm::Checkout} through the one way the core asks a challenge ({@see Challenges}). While a
 * challenge plugin is on, every checkout a caller who is nobody starts or retries asks it.
 */
final readonly class CheckoutChallenges
{
    /**
     * @param  Challenges  $challenges  The challenge plugin.
     */
    public function __construct(
        private Challenges $challenges,
    ) {}

    /**
     * Issue a checkout's challenge for a caller.
     *
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return Challenge|Refusal A refusal with code `unavailable` when no challenge plugin can be had, or
     *                           its own when it cannot issue one now.
     */
    public function issue(string $callerAddress): Challenge|Refusal
    {
        return $this->challenges->issue(ChallengeForm::Checkout, $callerAddress);
    }

    /**
     * Judge the answer to a checkout's challenge.
     *
     * @param  string  $answer  The answer as sent: the challenge's id as it was given, a full stop and the response.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function.
     * @return bool|Refusal Whether it passed; a refusal with code `unavailable` when it cannot be judged now.
     */
    public function passes(#[\SensitiveParameter] string $answer, string $callerAddress): bool|Refusal
    {
        return $this->challenges->passes(ChallengeForm::Checkout, $answer, $callerAddress);
    }

    /**
     * Whether a challenge plugin is on, so that a checkout by a caller who is nobody asks it.
     */
    public function canAsk(): bool
    {
        return $this->challenges->canAsk();
    }
}
