<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\MemoryPluginCache;

/**
 * What the core hands a plugin when the registry makes it (INT-6, INT-11): its name, its
 * settings as saved, its own store, its own short-lived memory, the seconds one call to it may take,
 * which the guard holds every call to, so that a call that asks its outside system several times can
 * stop within them, and the organization's time zone, in which a day is the organization's day (OPS-9). A plugin's class takes it as the constructor parameter named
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
     * @param  int  $callSeconds  The seconds one call to it may take: the setting `pluginCallSeconds`, at least 1; its default in a plugin's own test.
     * @param  \DateTimeZone  $timeZone  The organization's time zone (OPS-9); UTC in a plugin's own test.
     */
    public function __construct(
        public string $name,
        public PluginSettings $settings,
        public PluginStore $store,
        public PluginCache $cache = new MemoryPluginCache,
        public int $callSeconds = IntegrationSettings::DEFAULT_CALL_SECONDS,
        public \DateTimeZone $timeZone = new \DateTimeZone('UTC'),
    ) {}
}
