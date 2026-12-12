<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Checkouts\Checkout;
use App\Support\Secrets\Keyring;
use App\Support\Settings\StoredSecret;

/**
 * The payers' entries waiting on their checkouts, as a re-encryptable store (docs/design.md SEC-64,
 * PAY-1): each is kept under the keyring on its checkout and named by the checkout's id. A replaced master
 * key encrypts each again under the row's lock; the entry itself does not change. An entry is held only
 * until what it was given for is settled, so the store is mostly empty.
 */
final readonly class CheckoutEntryStore implements ReencryptableStore
{
    /**
     * @param  Keyring  $keyring  Encrypts the entries.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Checkout entries waiting';
    }

    /**
     * The entries under old keys, read a chunk at a time.
     *
     * @return iterable<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): iterable
    {
        foreach (Checkout::query()->whereNotNull('encrypted_entry')->orderBy('id')->lazyById() as $checkout) {
            $stored = (string) $checkout->encrypted_entry;
            if ($this->keyring->needsReencryption(CheckoutEntries::purpose(), $stored)) {
                yield new StoredSecret($checkout->public_id, StoredSecret::keysOf($stored));
            }
        }
    }

    /**
     * The checkouts' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['checkouts.encrypted_entry'];
    }

    /**
     * It can.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Encrypt one entry again, read under its row's lock. The caller is inside a transaction, with its
     * actor set.
     *
     * @param  StoredSecret  $secret  An entry {@see listUnderOldKeys()} named.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $checkout = Checkout::query()->where('public_id', $secret->id)->lockForUpdate()->first();
        $stored = $checkout?->encrypted_entry;
        if ($checkout === null || $stored === null || ! $this->keyring->needsReencryption(CheckoutEntries::purpose(), $stored)) {
            return false;
        }
        $checkout->encrypted_entry = $this->keyring->encrypt(CheckoutEntries::purpose(), $this->keyring->decrypt(CheckoutEntries::purpose(), $stored));
        $checkout->save();

        return true;
    }
}
