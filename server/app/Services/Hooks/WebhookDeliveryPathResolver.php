<?php

declare(strict_types=1);

namespace App\Services\Hooks;

use App\Contracts\PathRecordResolver;
use App\Support\Hooks\WebhookDeliveryRecord;
use App\Support\PublicId;

/**
 * Resolves `webhookDeliveryId` in a path (docs/design.md SEC-10): a delivery of the log, whatever it
 * stands at, by its public id.
 */
final readonly class WebhookDeliveryPathResolver implements PathRecordResolver
{
    /**
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     */
    public function __construct(private WebhookDeliveries $deliveries) {}

    /**
     * The delivery an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?WebhookDeliveryRecord
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->deliveries->find($value);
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
