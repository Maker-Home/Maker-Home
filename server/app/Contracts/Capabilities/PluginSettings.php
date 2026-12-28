<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A plugin's settings as saved, secrets decrypted (INT-6): read-only, handed to the
 * plugin in its {@see PluginContext}. Only the keys its manifest declares are here, and a key that
 * has no value is not set. A plain value that is not saved reads as the default its manifest declares (INT-2),
 * so a plugin keeps no default of its own. The values are kept out of dumps, so a secret is not written to a log by
 * accident (LOG-3).
 */
final readonly class PluginSettings
{
    /**
     * @param  array<string, string|int|float|bool|array<array-key, mixed>>  $values  The values, by key: a pick
     *                                                                                or a map of picks as kept (INT-17).
     * @param  array<string, string|int|float|bool>  $defaults  The defaults the manifest declares, by key.
     */
    public function __construct(#[\SensitiveParameter] private array $values, private array $defaults = []) {}

    /** Whether the key has a saved value; a default is not one. */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /** A text value, or an address, or its default; null when neither is set or it is not text. */
    public function text(string $key): ?string
    {
        $value = $this->plain($key);

        return is_string($value) ? $value : null;
    }

    /** A whole number, or its default; null when neither is set or it is not one. */
    public function integer(string $key): ?int
    {
        $value = $this->plain($key);

        return is_int($value) ? $value : null;
    }

    /** A number, or its default; null when neither is set or it is not one. */
    public function number(string $key): int|float|null
    {
        $value = $this->plain($key);

        return is_int($value) || is_float($value) ? $value : null;
    }

    /** Yes or no, or its default; null when neither is set or it is not one. */
    public function boolean(string $key): ?bool
    {
        $value = $this->plain($key);

        return is_bool($value) ? $value : null;
    }

    /** A pick (INT-17); null when it is not set or not one. */
    public function choice(string $key): ?SettingChoice
    {
        return SettingChoice::fromKept($this->values[$key] ?? null);
    }

    /**
     * A map of picks (INT-17): by the core's entry, the fields set, each a pick or yes or no. Empty when it
     * is not set.
     *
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
     * The value saved under a key, or the manifest's default where none is.
     *
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    private function plain(string $key): string|int|float|bool|array|null
    {
        return $this->values[$key] ?? $this->defaults[$key] ?? null;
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
