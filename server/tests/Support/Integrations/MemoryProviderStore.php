<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ProviderStore;

/**
 * A provider's own store in memory, for a provider's test that runs without the application.
 */
final class MemoryProviderStore implements ProviderStore
{
    /** @var array<string, string|int|float|bool|array<array-key, mixed>> The values, by key. */
    private array $values = [];

    /** @var array<string, string> The secrets, by key. */
    private array $secrets = [];

    /**
     * The value under a key.
     *
     * @param  string  $key  The key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    #[\Override]
    public function get(string $key): string|int|float|bool|array|null
    {
        return $this->values[$key] ?? null;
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
        unset($this->secrets[$key]);
        $this->values[$key] = $value;
    }

    /**
     * The secret under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function getSecret(string $key): ?string
    {
        return $this->secrets[$key] ?? null;
    }

    /**
     * Keep a secret under a key, in place of a value.
     *
     * @param  string  $key  The key.
     * @param  string  $secret  The secret.
     */
    #[\Override]
    public function putSecret(string $key, #[\SensitiveParameter] string $secret): void
    {
        unset($this->values[$key]);
        $this->secrets[$key] = $secret;
    }

    /**
     * Keep nothing under a key.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function forget(string $key): void
    {
        unset($this->values[$key], $this->secrets[$key]);
    }
}
