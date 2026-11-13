<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider's settings as saved, secrets decrypted (docs/design.md INT-6): read-only, handed to the
 * provider in its {@see ProviderContext}. Only the keys its manifest declares are here, and a key that
 * has no value is not set. The values are kept out of dumps, so a secret is not written to a log by
 * accident (LOG-3).
 */
final readonly class ProviderSettings
{
    /**
     * @param  array<string, string|int|float|bool>  $values  The values, by key.
     */
    public function __construct(#[\SensitiveParameter] private array $values) {}

    /**
     * Whether the key has a value.
     *
     * @param  string  $key  The setting's key.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /**
     * A text value, or an address; null when it is not set or not text.
     *
     * @param  string  $key  The setting's key.
     */
    public function text(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * A whole number; null when it is not set or not one.
     *
     * @param  string  $key  The setting's key.
     */
    public function integer(string $key): ?int
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * A number; null when it is not set or not one.
     *
     * @param  string  $key  The setting's key.
     */
    public function number(string $key): int|float|null
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * Yes or no; null when it is not set or not one.
     *
     * @param  string  $key  The setting's key.
     */
    public function boolean(string $key): ?bool
    {
        $value = $this->values[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * The keys that are set, and never their values.
     *
     * @return array{keys: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['keys' => array_keys($this->values)];
    }
}
