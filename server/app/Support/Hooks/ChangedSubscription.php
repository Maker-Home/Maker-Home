<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Models\Hooks\WebhookSubscription;

/**
 * A subscription just changed, with the new signing secret its change of address made, as it is shown
 * this once (docs/design.md INT-8, R70). The secret is kept only encrypted, and nothing reads it back for
 * a person again.
 */
final readonly class ChangedSubscription
{
    /**
     * @param  WebhookSubscription  $subscription  The subscription, saved.
     * @param  ?string  $signingSecret  Its new signing secret, in plain text; null when its address did not
     *                                  change, and the secret it had stands.
     */
    public function __construct(
        public WebhookSubscription $subscription,
        #[\SensitiveParameter] public ?string $signingSecret,
    ) {}
}
