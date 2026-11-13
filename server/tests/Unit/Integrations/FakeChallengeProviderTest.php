<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeProvider;
use Tests\Support\Integrations\Conformance\ChallengeProviderConformance;
use Tests\Support\Integrations\FakeChallengeProvider;

/**
 * The fake challenge provider passes its contract's conformance suite (docs/design.md INT-5, SEC-15).
 */
final class FakeChallengeProviderTest extends ChallengeProviderConformance
{
    /**
     * A fresh fake challenge provider.
     */
    #[\Override]
    protected function challenges(): ChallengeProvider
    {
        return new FakeChallengeProvider;
    }

    /**
     * The fake's passing answer.
     *
     * @param  Challenge  $challenge  The challenge.
     */
    #[\Override]
    protected function passingResponse(Challenge $challenge): string
    {
        return FakeChallengeProvider::passingResponse($challenge);
    }
}
