<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Support\Secrets\Keyring;
use App\Support\Settings\StoredSecret;

/**
 * The saved methods' tokens as a re-encryptable store (docs/design.md SEC-64, PAY-3): each token is kept
 * under the keyring on its method's record and named by the method's id, and a token refused here and
 * waiting to be removed at its company on its removal, named by the removal's id. A replaced master key encrypts
 * each again under the row's lock; the token itself does not change.
 */
final readonly class PaymentMethodTokens implements ReencryptableStore
{
    /**
     * @param  Keyring  $keyring  Encrypts the tokens.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Saved payment method tokens';
    }

    /**
     * The tokens under old keys, read a chunk at a time.
     *
     * @return iterable<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): iterable
    {
        foreach (PaymentMethod::query()->orderBy('id')->lazyById() as $method) {
            if ($this->keyring->needsReencryption(PaymentMethods::tokenPurpose(), $method->token)) {
                yield new StoredSecret($method->public_id, StoredSecret::keysOf($method->token));
            }
        }
        foreach (MethodRemoval::query()->whereNotNull('encrypted_token')->orderBy('id')->lazyById() as $removal) {
            $token = (string) $removal->encrypted_token;
            if ($this->keyring->needsReencryption(PaymentMethods::tokenPurpose(), $token)) {
                yield new StoredSecret($removal->public_id, StoredSecret::keysOf($token));
            }
        }
    }

    /**
     * The methods' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['payment_methods.token', 'method_removals.encrypted_token'];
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
     * Encrypt one token again, read under its row's lock. The caller is inside a transaction, with its
     * actor set.
     *
     * @param  StoredSecret  $secret  A token {@see listUnderOldKeys()} named.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $method = PaymentMethod::query()->where('public_id', $secret->id)->lockForUpdate()->first();
        if ($method === null) {
            $removal = MethodRemoval::query()->where('public_id', $secret->id)->lockForUpdate()->first();
            if ($removal?->encrypted_token === null || ! $this->keyring->needsReencryption(PaymentMethods::tokenPurpose(), $removal->encrypted_token)) {
                return false;
            }
            $removal->encrypted_token = $this->keyring->encrypt(PaymentMethods::tokenPurpose(), $this->keyring->decrypt(PaymentMethods::tokenPurpose(), $removal->encrypted_token));
            $removal->save();

            return true;
        }
        if (! $this->keyring->needsReencryption(PaymentMethods::tokenPurpose(), $method->token)) {
            return false;
        }
        $method->token = $this->keyring->encrypt(PaymentMethods::tokenPurpose(), $this->keyring->decrypt(PaymentMethods::tokenPurpose(), $method->token));
        $method->save();

        return true;
    }
}
