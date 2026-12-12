<?php

declare(strict_types=1);

namespace Tests\Support\IncomingWebhooks;

use App\Contracts\IncomingWebhooks\WebhookEventIds;

/**
 * A stand-in for the question whether the webhook queue keeps the sender's id: the test states the answer.
 */
final readonly class StatedWebhookEventIds implements WebhookEventIds
{
    /**
     * @param  bool  $kept  The answer.
     */
    public function __construct(private bool $kept) {}

    /**
     * The answer the test stated.
     */
    #[\Override]
    public function isKept(): bool
    {
        return $this->kept;
    }
}
