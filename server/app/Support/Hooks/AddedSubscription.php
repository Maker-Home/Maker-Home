<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Models\Hooks\WebhookSubscription;

/**
 * A subscription just made, with its signing secret as it is shown this once (docs/design.md INT-8).
 * The secret is kept only encrypted, and nothing reads it back for a person again.
 */
final readonly class AddedSubscription
{
    /**
     * @param  WebhookSubscription  $subscription  The subscription, saved.
     * @param  string  $signingSecret  Its signing secret, in plain text.
     */
    public function __construct(
        public WebhookSubscription $subscription,
        #[\SensitiveParameter] public string $signingSecret,
    ) {}
}
