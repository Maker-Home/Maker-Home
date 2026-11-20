<?php

declare(strict_types=1);

namespace Plugins\Turnstile\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use Plugins\Turnstile\TurnstileApi;
use Plugins\Turnstile\TurnstilePlugin;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;

/**
 * The Turnstile plugin as a test drives it: made as the registry makes it, with both keys set unless a
 * test changes them, its memory in memory, its log in memory, and Cloudflare recorded.
 */
final class TurnstileHarness
{
    /** Cloudflare, recorded. */
    public readonly RecordedTurnstile $cloudflare;

    /** The plugin's own memory, which lasts the test. */
    public readonly MemoryPluginCache $cache;

    /** The log. */
    public readonly MemoryLogger $log;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->cloudflare = new RecordedTurnstile;
        $this->cache = new MemoryPluginCache;
        $this->log = new MemoryLogger;
    }

    /**
     * Both keys, as an admin saves them.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        return ['siteKey' => RecordedTurnstile::SITE_KEY, 'secretKey' => RecordedTurnstile::SECRET_KEY];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, string|null>  $changes  The settings to change.
     * @param  ?int  $now  The time its clock shows, in seconds since the epoch; Cloudflare's when null.
     */
    public function plugin(array $changes = [], ?int $now = null): TurnstilePlugin
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        return new TurnstilePlugin(
            new PluginContext('Turnstile', new PluginSettings($settings), new MemoryPluginStore, $this->cache),
            new TurnstileApi($this->cloudflare->http),
            new StoppedClock(new \DateTimeImmutable('@'.($now ?? $this->cloudflare->now))),
            $this->log,
        );
    }
}
