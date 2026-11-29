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
 * An outgoing webhook subscription, as the API gives it (docs/design.md INT-8): never with its signing
 * secret, which is shown once, when it is made.
 */
final readonly class WebhookSubscription
{
    /**
     * @param  PublicId  $id  The subscription's id.
     * @param  string  $address  The outside address.
     * @param  list<HookName>  $hooks  The hooks it chose.
     * @param  bool  $carriesPersonalData  Where false, a delivery carries ids and the names of the fields
     *                                     that changed, and no personal values.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken; null before the first. Derived.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $address,
        public array $hooks,
        public bool $carriesPersonalData,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[Derived] public ?\DateTimeInterface $lastDeliveredAt,
    ) {}

    /**
     * The answer for a subscription.
     *
     * @param  WebhookSubscriptionRecord  $subscription  The subscription, saved.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken.
     *
     * @throws \LogicException When it is a hardware's own, which has none and is never answered here.
     */
    public static function of(WebhookSubscriptionRecord $subscription, ?\DateTimeInterface $lastDeliveredAt): self
    {
        return new self(
            $subscription->publicId(),
            $subscription->address ?? throw new \LogicException('A subscription an admin made has an address.'),
            array_map(HookName::from(...), $subscription->hooks),
            $subscription->carries_personal_data,
            $subscription->created_at,
            $subscription->updated_at,
            $lastDeliveredAt,
        );
    }
}
