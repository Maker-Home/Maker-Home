<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\MemoryPluginCache;

/**
 * What the core hands a plugin when the registry makes it (docs/design.md INT-6): its name, its
 * settings as saved, its own store and its own short-lived memory. A plugin's class takes it as the constructor parameter named
 * `context`, beside any of the core's services it needs, which the container gives it by type.
 */
final readonly class PluginContext
{
    /**
     * @param  string  $name  The plugin's name, as its manifest gives it.
     * @param  PluginSettings  $settings  Its settings as saved.
     * @param  PluginStore  $store  Its own store.
     * @param  PluginCache  $cache  Its own memory of working state; one that lasts as long as the
     *                              context, in a plugin's own test.
     */
    public function __construct(
        public string $name,
        public PluginSettings $settings,
        public PluginStore $store,
        public PluginCache $cache = new MemoryPluginCache,
    ) {}
}
