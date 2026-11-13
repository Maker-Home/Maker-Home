<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What the core hands a provider when the registry makes it (docs/design.md INT-6): its name, its
 * settings as saved and its own store. A provider's class takes it as the constructor parameter named
 * `context`, beside any of the core's services it needs, which the container gives it by type.
 */
final readonly class ProviderContext
{
    /**
     * @param  string  $name  The provider's name, as its manifest gives it.
     * @param  ProviderSettings  $settings  Its settings as saved.
     * @param  ProviderStore  $store  Its own store.
     */
    public function __construct(
        public string $name,
        public ProviderSettings $settings,
        public ProviderStore $store,
    ) {}
}
