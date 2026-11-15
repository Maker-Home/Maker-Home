<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\SearchInterface;
use App\Enums\Integrations\SearchAbility;
use Tests\Support\Integrations\Conformance\SearchInterfaceConformance;
use Tests\Support\Integrations\FakeSearchEngine;
use Tests\Support\Integrations\FakeSearchPlugin;

/**
 * The fake search plugin passes its contract's conformance suite (docs/design.md INT-5, ADM-13).
 */
final class FakeSearchPluginTest extends SearchInterfaceConformance
{
    /**
     * A fake search plugin over an engine of its own.
     */
    #[\Override]
    protected function plugin(): SearchInterface
    {
        return new FakeSearchPlugin(new FakeSearchEngine);
    }

    /**
     * The abilities the fake declares.
     *
     * @return list<SearchAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return FakeSearchPlugin::ABILITIES;
    }
}
