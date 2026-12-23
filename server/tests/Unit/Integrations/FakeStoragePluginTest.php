<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\StorageInterface;
use App\Enums\Integrations\StorageAbility;
use Tests\Support\Integrations\Conformance\StorageInterfaceConformance;
use Tests\Support\Integrations\FakeStoragePlugin;

/**
 * The fake storage plugin passes its contract's conformance suite (INT-5,
 * `docs/reference/pluginsAndHooks.md`).
 */
final class FakeStoragePluginTest extends StorageInterfaceConformance
{
    /**
     * A fresh fake store.
     */
    #[\Override]
    protected function plugin(): StorageInterface
    {
        return new FakeStoragePlugin;
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<StorageAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return StorageAbility::cases();
    }
}
