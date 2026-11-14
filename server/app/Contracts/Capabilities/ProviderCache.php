<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider's own short-lived memory (docs/design.md INT-6, AUD-1): working state that outlives one call
 * and is not a record, such as a public certificate fetched to prove calls, or a mark that a warning was
 * given. It is the provider's alone, as its store is, and holds only what may be lost at any moment:
 * never a secret, and never a fact the system runs on. A value is kept for the seconds given and is then
 * gone.
 *
 * A write stands whatever becomes of the call it was made in: it is made at once when no transaction is
 * open, and otherwise once the outermost transaction has ended, committed or rolled back. So a value put
 * is read back by a later call, and may not yet be by the same one: a provider keeps what it needs within
 * one call itself.
 *
 * A claim is the one exception, for what must stand at once: claiming a key takes it for a time, at the
 * moment it is asked and whatever transaction is open, so that only one call of all the processes makes a
 * costly call out at a time, and a call killed half way leaves its claim to run out (SEC-45).
 */
interface ProviderCache
{
    /** The longest a value is kept, in seconds: a day. */
    public const int MAX_SECONDS = 86_400;

    /**
     * The value kept under a key; null when none is, or it has run out.
     *
     * @param  string  $key  The key, of the provider's choosing.
     */
    public function get(string $key): ?string;

    /**
     * Keep a value under a key for a time.
     *
     * @param  string  $key  The key, of the provider's choosing.
     * @param  string  $value  The value: never a secret.
     * @param  int  $seconds  How long it is kept, from 1 to {@see MAX_SECONDS}.
     *
     * @throws ProviderNonsense When the time is out of that range.
     */
    public function put(string $key, string $value, int $seconds): void;

    /**
     * Claim a key for a time, at once and for every process: true when it was free and is now this call's;
     * false while another call holds it. A claim is never given back: it runs out.
     *
     * @param  string  $key  The key, of the provider's choosing.
     * @param  int  $seconds  How long the claim stands, from 1 to {@see MAX_SECONDS}.
     *
     * @throws ProviderNonsense When the time is out of that range.
     */
    public function claim(string $key, int $seconds): bool;
}
