<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginStore;

/**
 * One plugin's own store (docs/design.md INT-6): {@see PluginStores}, held to that plugin's record.
 */
final readonly class OwnPluginStore implements PluginStore
{
    /**
     * @param  PluginStores  $stores  The stores.
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public function __construct(
        private PluginStores $stores,
        private int $pluginRecordId,
    ) {}

    /**
     * The value under a key.
     *
     * @param  string  $key  The key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    #[\Override]
    public function get(string $key): string|int|float|bool|array|null
    {
        return $this->stores->get($this->pluginRecordId, $key);
    }

    /**
     * Keep a value under a key.
     *
     * @param  string  $key  The key.
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
     */
    #[\Override]
    public function put(string $key, string|int|float|bool|array $value): void
    {
        $this->stores->put($this->pluginRecordId, $key, $value);
    }

    /**
     * The secret under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function getSecret(string $key): ?string
    {
        return $this->stores->getSecret($this->pluginRecordId, $key);
    }

    /**
     * Keep a secret under a key.
     *
     * @param  string  $key  The key.
     * @param  string  $secret  The secret.
     */
    #[\Override]
    public function putSecret(string $key, #[\SensitiveParameter] string $secret): void
    {
        $this->stores->putSecret($this->pluginRecordId, $key, $secret);
    }

    /**
     * Keep nothing under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function forget(string $key): void
    {
        $this->stores->forget($this->pluginRecordId, $key);
    }
}
