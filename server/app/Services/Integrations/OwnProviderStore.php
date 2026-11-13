<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderStore;

/**
 * One provider's own store (docs/design.md INT-6): {@see ProviderStores}, held to that provider's record.
 */
final readonly class OwnProviderStore implements ProviderStore
{
    /**
     * @param  ProviderStores  $stores  The stores.
     * @param  int  $providerRecordId  The provider's record.
     */
    public function __construct(
        private ProviderStores $stores,
        private int $providerRecordId,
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
        return $this->stores->get($this->providerRecordId, $key);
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
        $this->stores->put($this->providerRecordId, $key, $value);
    }

    /**
     * The secret under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function getSecret(string $key): ?string
    {
        return $this->stores->getSecret($this->providerRecordId, $key);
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
        $this->stores->putSecret($this->providerRecordId, $key, $secret);
    }

    /**
     * Keep nothing under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function forget(string $key): void
    {
        $this->stores->forget($this->providerRecordId, $key);
    }
}
