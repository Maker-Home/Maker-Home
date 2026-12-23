<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Contract\StringFormat;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * An outgoing webhook subscription, as the API gives it (INT-8): never with its signing secret, which is
 * shown once, when it is made or its address changed. Every delivery on it carries a hook's ids and the
 * names of the fields that changed, and never a fact of the hook.
 */
final readonly class WebhookSubscription
{
    /**
     * @param  string  $url  The outside URL every delivery is sent to.
     * @param  list<HookName>  $hooks  The hooks it chose.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken; null before the first. Derived.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public array $hooks,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[Derived] public ?\DateTimeInterface $lastDeliveredAt,
    ) {}

    /**
     * The answer for a saved subscription.
     *
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken; null before the first.
     *
     * @throws \LogicException When it is a hardware's own, which has none and is never answered here.
     */
    public static function of(WebhookSubscriptionRecord $subscription, ?\DateTimeInterface $lastDeliveredAt): self
    {
        return new self(
            $subscription->publicId(),
            $subscription->url ?? throw new \LogicException('A subscription an admin made has a URL.'),
            array_map(HookName::from(...), $subscription->hooks),
            $subscription->created_at,
            $subscription->updated_at,
            $lastDeliveredAt,
        );
    }
}
