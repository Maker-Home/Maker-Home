<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\PathRecordResolver;
use App\Models\Hooks\WebhookSubscription;
use App\Support\PublicId;

/**
 * Resolves `webhookSubscriptionId` in a path (docs/design.md SEC-10): a subscription that holds, by its
 * public id. One that was removed, like one that never was, is not found.
 */
final readonly class WebhookSubscriptionPathResolver implements PathRecordResolver
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /**
     * The subscription an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?WebhookSubscription
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->subscriptions->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
