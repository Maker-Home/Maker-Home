<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A plugin's settings as saved, secrets decrypted (docs/design.md INT-6): read-only, handed to the
 * plugin in its {@see PluginContext}. Only the keys its manifest declares are here, and a key that
 * has no value is not set. The values are kept out of dumps, so a secret is not written to a log by
 * accident (LOG-3).
 */
final readonly class PluginSettings
{
    /**
     * @param  array<string, string|int|float|bool|array<array-key, mixed>>  $values  The values, by key: a pick
     *                                                                                or a map of picks as kept (INT-17).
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
     * A pick (INT-17); null when it is not set or not one.
     *
     * @param  string  $key  The setting's key.
     */
    public function choice(string $key): ?SettingChoice
    {
        return SettingChoice::fromKept($this->values[$key] ?? null);
    }

    /**
     * A map of picks (INT-17): by the core's entry, the fields set, each a pick or yes or no. Empty when it
     * is not set.
     *
     * @param  string  $key  The setting's key.
     * @return array<string, array<string, SettingChoice|bool>>
     */
    public function choiceMap(string $key): array
    {
        $value = $this->values[$key] ?? null;
        $map = [];
        foreach (is_array($value) ? $value : [] as $entry => $fields) {
            foreach (is_array($fields) ? $fields : [] as $field => $kept) {
                $read = is_bool($kept) ? $kept : SettingChoice::fromKept($kept);
                if ($read !== null) {
                    $map[(string) $entry][(string) $field] = $read;
                }
            }
        }

        return $map;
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
