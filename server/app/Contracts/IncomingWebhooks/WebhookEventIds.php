<?php

declare(strict_types=1);

namespace App\Contracts\IncomingWebhooks;

/**
 * Whether the webhook queue keeps the sender's own id for a call (INT-9).
 *
 * While the column that holds the id is missing, a call is stored with no id and none is looked for, and
 * the door stores every proven call. It is learned once a process: a statement that fails on a missing
 * column would end the door's transaction, so the column is asked about and never tried.
 */
interface WebhookEventIds
{
    /** Whether the column for the sender's id is there. */
    public function isKept(): bool;
}
