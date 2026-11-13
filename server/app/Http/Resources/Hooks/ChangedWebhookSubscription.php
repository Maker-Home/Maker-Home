<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Support\Contract\MayBeLeftOut;

/**
 * A subscription just changed (docs/design.md INT-8, R70), with the new signing secret where its address
 * changed: the one answer, beside the one that adds a subscription, that ever carries a secret.
 */
final readonly class ChangedWebhookSubscription
{
    /**
     * @param  WebhookSubscription  $webhookSubscription  The subscription.
     * @param  ?string  $signingSecret  The new secret each delivery is signed with, made because the address changed. Present only then, shown this once and never again.
     */
    public function __construct(
        public WebhookSubscription $webhookSubscription,
        #[MayBeLeftOut, \SensitiveParameter] public ?string $signingSecret,
    ) {}
}
