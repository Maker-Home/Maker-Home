<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider's own store for its state (docs/design.md INT-6, codingStandards Dependencies, providers
 * and hooks): values it keeps between calls, such as where an import got to, by keys of its own. The
 * core gives each provider one, and no provider reaches another's. A value is any JSON value. A write is
 * a change to a record, so it is made inside the caller's transaction and audited as the caller's doing.
 * It holds nothing the system runs on: standing and what is owed are never read back from it (P14).
 */
interface ProviderStore
{
    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 200;

    /**
     * The value kept under a key; null when none is.
     *
     * @param  string  $key  The provider's own key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function get(string $key): string|int|float|bool|array|null;

    /**
     * Keep a value under a key, in place of any before it.
     *
     * @param  string  $key  The provider's own key, 1 to {@see KEY_MAX_LENGTH} characters.
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function put(string $key, string|int|float|bool|array $value): void;

    /**
     * Keep nothing under a key any more.
     *
     * @param  string  $key  The provider's own key.
     */
    public function forget(string $key): void;
}
