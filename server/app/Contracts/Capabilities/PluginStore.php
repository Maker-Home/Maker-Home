<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A plugin's own store for its state (docs/design.md INT-6, codingStandards Dependencies, plugins
 * and hooks): values it keeps between calls, such as where an import got to, by keys of its own. The
 * core gives each plugin one, and no plugin reaches another's. A value is any JSON value. A write is
 * a change to a record, so it is made inside the caller's transaction, or in a short one of its own where
 * none is open, and audited as the caller's doing.
 * It holds nothing the system runs on: standing and what is owed are never read back from it (P14).
 *
 * A credential the plugin must keep, such as a renewal value its outside service rotates, is kept with
 * {@see putSecret()}: encrypted, and never in the audit trail (SEC-4, AUD-9). {@see put()} is never given a
 * secret, since its values are kept as they are and shown in the trail. One key holds one value, a secret
 * or not, and each write replaces whatever it held; {@see get()} answers null for a key that holds a
 * secret, and {@see getSecret()} null for one that holds a value that is not.
 */
interface PluginStore
{
    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 200;

    /**
     * The value kept under a key; null when none is.
     *
     * @param  string  $key  The plugin's own key.
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function get(string $key): string|int|float|bool|array|null;

    /**
     * Keep a value under a key, in place of any before it.
     *
     * @param  string  $key  The plugin's own key, 1 to {@see KEY_MAX_LENGTH} characters.
     * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function put(string $key, string|int|float|bool|array $value): void;

    /**
     * The secret kept under a key; null when none is.
     *
     * @param  string  $key  The plugin's own key.
     */
    public function getSecret(string $key): ?string;

    /**
     * Keep a secret under a key, encrypted, in place of anything before it.
     *
     * @param  string  $key  The plugin's own key, 1 to {@see KEY_MAX_LENGTH} characters.
     * @param  string  $secret  The secret.
     *
     * @throws \InvalidArgumentException When the key is empty or too long.
     */
    public function putSecret(string $key, #[\SensitiveParameter] string $secret): void;

    /**
     * Keep nothing under a key any more.
     *
     * @param  string  $key  The plugin's own key.
     */
    public function forget(string $key): void;
}
