<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Models\Hardware\Hardware;
use App\Models\Hooks\WebhookSubscription;
use App\Support\Hooks\HookSecretOfKey;
use App\Support\IntegrationKeys\KeyText;

/**
 * A piece of hardware's own subscription, by which the server tells it of a change (docs/design.md HW-7,
 * INT-8): made, or given a new secret, when its key is made or replaced, which is when the key's text is
 * held, the secret worked out from that text ({@see HookSecretOfKey}); removed, its secret erased, when its
 * key is revoked. A key made before this has none until it is replaced once. It writes only through
 * {@see WebhookSubscriptions}, the one place a subscription is written, and announces none of it.
 */
final readonly class HardwareSubscriptions
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  Where a subscription is written.
     */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /**
     * Give a piece's subscription the secret of its new key, making it where the piece holds none. The
     * caller is inside the transaction that makes or replaces the key, with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     * @param  KeyText  $key  The key's text, whole, which is never kept.
     */
    public function keyed(int $hardwareKey, #[\SensitiveParameter] KeyText $key): void
    {
        $this->subscriptions->keyHardware($hardwareKey, HookSecretOfKey::of($key));
    }

    /**
     * Remove a piece's subscription, as its key is revoked. The caller is inside the revoke's transaction.
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    public function ended(int $hardwareKey): void
    {
        $this->subscriptions->removeHardware($hardwareKey);
    }

    /**
     * Set where a piece's subscription is delivered.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  ?string  $address  `http://{address}:{port}/hook`, already checked; null for none.
     * @return bool Whether the piece holds a subscription.
     */
    public function placed(Hardware $hardware, ?string $address): bool
    {
        return $this->subscriptions->placeHardware($hardware->id, $address);
    }

    /**
     * The subscription each of some pieces holds.
     *
     * @param  list<Hardware>  $hardware  The pieces.
     * @return array<int, WebhookSubscription> By the piece's row key; one that holds none is left out.
     */
    public function of(array $hardware): array
    {
        return $this->subscriptions->ofHardware(array_map(static fn (Hardware $piece): int => $piece->id, $hardware));
    }
}
