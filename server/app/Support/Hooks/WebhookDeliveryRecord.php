<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Services\Hooks\WebhookDeliveries;

/**
 * One delivery of a hook to an outgoing webhook, as {@see WebhookDeliveries} reads it from its working
 * table (docs/design.md INT-8): what a path's `webhookDeliveryId` names. Every id here that leaves the
 * server is a public id; the two row keys stay inside.
 */
final readonly class WebhookDeliveryRecord
{
    /**
     * @param  int  $rowId  The delivery's row key.
     * @param  string  $publicId  The delivery's public id.
     * @param  int  $subscriptionRowId  The subscription's row key.
     * @param  string  $subscriptionId  The subscription's public id.
     * @param  string  $hookId  The hook's public id.
     * @param  HookName  $hookName  The hook.
     * @param  WebhookDeliveryState  $state  Where it stands.
     * @param  int  $attempts  How many times it has been sent.
     * @param  ?\DateTimeImmutable  $lastAttemptAt  When it was last sent; null before the first.
     * @param  ?\DateTimeImmutable  $nextAttemptAt  When it is next to be sent; null when nothing is planned.
     * @param  ?int  $lastStatus  The HTTP status the address last answered; null when it never answered.
     * @param  string  $body  The body as it is sent, JSON text.
     */
    public function __construct(
        public int $rowId,
        public string $publicId,
        public int $subscriptionRowId,
        public string $subscriptionId,
        public string $hookId,
        public HookName $hookName,
        public WebhookDeliveryState $state,
        public int $attempts,
        public ?\DateTimeImmutable $lastAttemptAt,
        public ?\DateTimeImmutable $nextAttemptAt,
        public ?int $lastStatus,
        public string $body,
    ) {}
}
