<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginNonsense;
use App\Services\RateLimits\AfterTransactions;
use Illuminate\Contracts\Cache\Repository;

/**
 * One plugin's memory (docs/design.md INT-6, AUD-1), in Laravel's cache, which is working state: each
 * key is held under the plugin's record, so no plugin reads or writes another's. A write is made
 * outside any transaction ({@see AfterTransactions}), so it stands when the call it was made in is
 * refused and rolled back. A claim is taken at once, on a store no transaction delays or undoes
 * ({@see PluginClaims}).
 */
final readonly class OwnPluginCache implements PluginCache
{
    /**
     * @param  Repository  $cache  Laravel's cache.
     * @param  AfterTransactions  $after  Writes outside any transaction.
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  PluginClaims  $claims  Where a claim is taken.
     */
    public function __construct(
        private Repository $cache,
        private AfterTransactions $after,
        private int $pluginRecordId,
        private PluginClaims $claims,
    ) {}

    /**
     * The value under a key, while it has not run out.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function get(string $key): ?string
    {
        $value = $this->cache->get($this->keyOf($key));

        return is_string($value) ? $value : null;
    }

    /**
     * Keep a value under a key for a time, once no transaction is open.
     *
     * @param  string  $key  The key.
     * @param  string  $value  The value.
     * @param  int  $seconds  How long it is kept.
     *
     * @throws PluginNonsense When the time is out of range.
     */
    #[\Override]
    public function put(string $key, string $value, int $seconds): void
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new PluginNonsense('A value is kept for 1 to '.self::MAX_SECONDS.' seconds.');
        }
        $cacheKey = $this->keyOf($key);
        $this->after->run(function () use ($cacheKey, $value, $seconds): void {
            $this->cache->put($cacheKey, $value, $seconds);
        });
    }

    /**
     * Claim a key for a time, at once.
     *
     * @param  string  $key  The key.
     * @param  int  $seconds  How long the claim stands.
     *
     * @throws PluginNonsense When the time is out of range.
     */
    #[\Override]
    public function claim(string $key, int $seconds): bool
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new PluginNonsense('A key is claimed for 1 to '.self::MAX_SECONDS.' seconds.');
        }

        return $this->claims->claim($this->keyOf($key), $seconds);
    }

    /**
     * The cache's key for one of the plugin's: its record and a fingerprint of the key, so any key a
     * plugin chooses fits.
     *
     * @param  string  $key  The plugin's key.
     */
    private function keyOf(string $key): string
    {
        return 'plugin.'.$this->pluginRecordId.'.'.hash('sha256', $key);
    }
}
