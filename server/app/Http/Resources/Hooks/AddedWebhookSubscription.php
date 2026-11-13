<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

/**
 * A subscription just made, with its signing secret (docs/design.md INT-8): the one answer that ever
 * carries the secret.
 */
final readonly class AddedWebhookSubscription
{
    /**
     * @param  WebhookSubscription  $webhookSubscription  The subscription.
     * @param  string  $signingSecret  The secret each delivery is signed with. Shown this once and never again.
     */
    public function __construct(
        public WebhookSubscription $webhookSubscription,
        #[\SensitiveParameter] public string $signingSecret,
    ) {}
}
