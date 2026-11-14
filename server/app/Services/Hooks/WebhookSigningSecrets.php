<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Hooks\WebhookSubscription;
use App\Support\Settings\StoredSecret;

/**
 * The outgoing webhooks' signing secrets as a re-encryptable store (docs/design.md SEC-64, INT-8): each
 * is named by its subscription's public id, live subscriptions only, since removing one erases its secret
 * (R65), and encrypted again through
 * {@see WebhookSubscriptions} under its row's lock, so a receiver goes on verifying with the same secret.
 */
final readonly class WebhookSigningSecrets implements ReencryptableStore
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Outgoing webhook signing secrets';
    }

    /**
     * The secrets under old keys.
     *
     * @return list<StoredSecret>
     *
     * @throws \RuntimeException When a stored secret is not in the encrypted form.
     */
    #[\Override]
    public function underOldKeys(): array
    {
        return array_map(
            static fn (WebhookSubscription $subscription): StoredSecret => new StoredSecret($subscription->public_id, StoredSecret::keysOf((string) $subscription->encrypted_signing_secret)),
            $this->subscriptions->secretsUnderOldKeys(),
        );
    }

    /**
     * The subscriptions' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return ['webhook_subscriptions.encrypted_signing_secret'];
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
     * @param  StoredSecret  $secret  A secret {@see underOldKeys()} named.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->subscriptions->reencryptSecret($secret->id);
    }
}
