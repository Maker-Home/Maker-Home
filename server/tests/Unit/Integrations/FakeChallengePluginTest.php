<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeInterface;
use Tests\Support\Integrations\Conformance\ChallengeInterfaceConformance;
use Tests\Support\Integrations\FakeChallengePlugin;

/**
 * The fake challenge plugin passes its contract's conformance suite (docs/design.md INT-5, SEC-15).
 */
final class FakeChallengePluginTest extends ChallengeInterfaceConformance
{
    /**
     * A fresh fake challenge plugin.
     */
    #[\Override]
    protected function challenges(): ChallengeInterface
    {
        return new FakeChallengePlugin;
    }

    /**
     * The fake's passing answer.
     *
     * @param  Challenge  $challenge  The challenge.
     */
    #[\Override]
    protected function passingResponse(Challenge $challenge): string
    {
        return FakeChallengePlugin::passingResponse($challenge);
    }
}
