<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Models\Hardware\Hardware;
use App\Models\Hooks\WebhookSubscription;
use App\Support\Hooks\HookSecretOfKey;
use App\Support\IntegrationKeys\KeyText;

/**
 * A piece of hardware's own subscription, by which the server tells it of a change (HW-7, INT-8).
 *
 * It is made, or given a new secret, when the piece's key is made or replaced, which is when the key's
 * text is held, the secret worked out from that text ({@see HookSecretOfKey}); it is removed, its secret
 * erased, when the key is revoked. A piece whose key was made with no subscription has none until the key
 * is replaced. It writes only through {@see WebhookSubscriptions}, and announces none of it.
 */
final readonly class HardwareSubscriptions
{
    /** The one place a subscription is written. */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /**
     * Give a piece's subscription the secret of its new key, making it where the piece holds none. The
     * caller is inside the transaction that makes or replaces the key, with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     * @param  KeyText  $key  Whole, and never kept.
     */
    public function keyed(int $hardwareKey, #[\SensitiveParameter] KeyText $key): void
    {
        $this->subscriptions->keyHardware($hardwareKey, HookSecretOfKey::of($key));
    }

    /** Remove a piece's subscription, by the piece's row key, as its key is revoked; the caller is inside the revoke's transaction. */
    public function ended(int $hardwareKey): void
    {
        $this->subscriptions->removeHardware($hardwareKey);
    }

    /**
     * Set where a piece's subscription is delivered.
     *
     * @param  ?string  $url  `http://{address}:{port}/hook`, already checked; null for none.
     * @return bool Whether the piece holds a subscription.
     */
    public function placed(Hardware $hardware, ?string $url): bool
    {
        return $this->subscriptions->placeHardware($hardware->id, $url);
    }

    /**
     * The subscription each of some pieces holds.
     *
     * @param  list<Hardware>  $hardware
     * @return array<int, WebhookSubscription> By the piece's row key; one that holds none is left out.
     */
    public function of(array $hardware): array
    {
        return $this->subscriptions->ofHardware(array_map(static fn (Hardware $piece): int => $piece->id, $hardware));
    }
}
