<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\SecondFactor\Authenticator;
use App\Support\Settings\StoredSecret;

/**
 * The authenticator apps' secrets as a re-encryptable store (docs/design.md SEC-64): each is named by its
 * authenticator's public id and encrypted again through {@see SecondFactorService} under its row's lock,
 * so the person's app goes on working with the same secret.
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
     * The secrets under old keys, a chunk of rows at a time.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        yield from $this->factors->secretsUnderOldKeys();
    }

    /**
     * The authenticators' encrypted column.
     *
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
     * Encrypt one secret again. The caller is inside a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A secret {@see listUnderOldKeys()} named.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->factors->reencryptSecret($secret->id);
    }
}
