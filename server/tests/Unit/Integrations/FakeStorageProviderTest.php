<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\StorageProvider;
use App\Enums\Integrations\StorageProviderAbility;
use Tests\Support\Integrations\Conformance\StorageProviderConformance;
use Tests\Support\Integrations\FakeStorageProvider;

/**
 * The fake storage provider passes its contract's conformance suite (docs/design.md INT-5, section 6.2).
 */
final class FakeStorageProviderTest extends StorageProviderConformance
{
    /**
     * A fresh fake store.
     */
    #[\Override]
    protected function provider(): StorageProvider
    {
        return new FakeStorageProvider;
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<StorageProviderAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return StorageProviderAbility::cases();
    }
}
