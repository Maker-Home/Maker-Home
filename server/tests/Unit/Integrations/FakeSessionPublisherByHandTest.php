<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\SessionPublisherInterface;
use Tests\Support\Integrations\Conformance\SessionPublisherInterfaceConformance;
use Tests\Support\Integrations\FakeSessionPublisherPlugin;

/**
 * The fake session publisher made for a place posted by hand passes its contract's conformance suite on the
 * path of such a place (docs/design.md INT-5, EVT-38): every call refuses with words and a code other than
 * `unavailable`, so each listing waits for a person.
 */
final class FakeSessionPublisherByHandTest extends SessionPublisherInterfaceConformance
{
    /**
     * A fresh fake publisher for a place posted by hand.
     */
    #[\Override]
    protected function publisher(): SessionPublisherInterface
    {
        return new FakeSessionPublisherPlugin(byHand: true);
    }

    /**
     * The place takes listings only by hand.
     */
    #[\Override]
    protected function postedByHand(): bool
    {
        return true;
    }
}
