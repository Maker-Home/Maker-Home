<?php

declare(strict_types=1);

namespace App\Contracts\IncomingWebhooks;

/**
 * Whether the webhook queue keeps the sender's own id for a call (docs/design.md R205, and the standards:
 * code survives a pending migration). Until the migration that adds the column is applied, a call is
 * stored with no id and none is looked for, so the door stores every proven call as it did before. It is
 * learned once a process: a statement that fails on a missing column would end the door's transaction, so
 * the column is asked about and never tried.
 */
interface WebhookEventIds
{
    /**
     * Whether the column for the sender's id is there.
     */
    public function isKept(): bool;
}
