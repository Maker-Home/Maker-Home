<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\MemoryProviderCache;

/**
 * What the core hands a provider when the registry makes it (docs/design.md INT-6): its name, its
 * settings as saved, its own store and its own short-lived memory. A provider's class takes it as the constructor parameter named
 * `context`, beside any of the core's services it needs, which the container gives it by type.
 */
final readonly class ProviderContext
{
    /**
     * @param  string  $name  The provider's name, as its manifest gives it.
     * @param  ProviderSettings  $settings  Its settings as saved.
     * @param  ProviderStore  $store  Its own store.
     * @param  ProviderCache  $cache  Its own memory of working state; one that lasts as long as the
     *                                context, in a provider's own test.
     */
    public function __construct(
        public string $name,
        public ProviderSettings $settings,
        public ProviderStore $store,
        public ProviderCache $cache = new MemoryProviderCache,
    ) {}
}
