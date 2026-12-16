<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\PathRecordResolver;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\PublicId;

/**
 * Resolves `incomingWebhookId` in a path (docs/design.md SEC-10): a stored incoming call, by its id.
 */
final readonly class IncomingWebhookPathResolver implements PathRecordResolver
{
    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     */
    public function __construct(private IncomingWebhookRows $rows) {}

    /**
     * The call an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?IncomingWebhookRow
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->rows->find($value);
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
