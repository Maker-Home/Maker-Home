<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\SecondFactor\Authenticator;
use App\Support\Settings\StoredSecret;

/**
 * The authenticator apps' secrets as a re-encryptable store (SEC-64): each is named by its
 * authenticator's public id and encrypted again under its row's lock, so the person's app goes on working
 * with the same secret.
 */
final readonly class AuthenticatorSecrets implements ReencryptableStore
{
    /**
     * @param  SecondFactorService  $factors  The second factors.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Authenticator app secrets';
    }

    /**
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        yield from $this->factors->secretsUnderOldKeys();
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['authenticators.encrypted_secret'];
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
     * Encrypt one secret again, inside the transaction in hand with its actor set.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->factors->reencryptSecret($secret->id);
    }
}
