<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Contract\StringFormat;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * An outgoing webhook subscription, as the API gives it (INT-8). Its signing secret is shown once, by the
 * write that made it, adding the subscription or changing its address, and left out of every other answer;
 * it stays out of the record's tag. Every delivery on it carries a hook's ids and the names of the fields that
 * changed, and never a fact of the hook.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'https://hooks.example.org/makerhome', 'hooks' => ['person.created'], 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'lastDeliveredAt' => '2030-05-04T18:30:02Z'])]
final readonly class WebhookSubscription
{
    /**
     * @param  string  $url  The outside URL every delivery is sent to.
     * @param  list<HookName>  $hooks  The hooks it chose.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken; null before the first. Derived.
     * @param  ?string  $signingSecret  The secret each delivery is signed with: given only by the write that made it, adding the subscription or changing its address, shown that once and never again, and left out of every other answer.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        #[AtMost(HookName::class)] public array $hooks,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[Derived] public ?\DateTimeInterface $lastDeliveredAt,
        #[MayBeLeftOut, \SensitiveParameter] public ?string $signingSecret = null,
    ) {}

    /**
     * The answer for a saved subscription.
     *
     * @param  ?\DateTimeInterface  $lastDeliveredAt  When a delivery on it was last taken; null before the first.
     * @param  ?string  $signingSecret  The signing secret the write that answers it just made; null for any other answer.
     *
     * @throws \LogicException When it is a hardware's own, which has none and is never answered here.
     */
    public static function of(WebhookSubscriptionRecord $subscription, ?\DateTimeInterface $lastDeliveredAt, #[\SensitiveParameter] ?string $signingSecret = null): self
    {
        return new self(
            $subscription->publicId(),
            $subscription->url ?? throw new \LogicException('A subscription an admin made has a URL.'),
            array_map(HookName::from(...), $subscription->hooks),
            $subscription->created_at,
            $subscription->updated_at,
            $lastDeliveredAt,
            $signingSecret,
        );
    }
}
