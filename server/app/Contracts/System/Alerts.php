<?php

declare(strict_types=1);

namespace App\Contracts\System;

use App\Support\Refusal;

/**
 * Posts an alert where the settings say (docs/design.md LOG-5, SLK-6): the contract the log's alert channel
 * sends through, so an error reaches a person without the scheduler or the job queue having to run.
 *
 * An alert is posted at once, to a shared place, never to a person, and carries nothing personal
 * (SLK-9): only what the caller gives, which is the error's message and the request it belongs to.
 */
interface Alerts
{
    /**
     * Post one alert.
     *
     * @param  string  $text  The alert, plain text.
     * @param  string  $idempotencyKey  What the transport is given, so a retry posts once.
     * @return true|Refusal A refusal with code `channelUnsupported` when no place is set or the transport
     *                      set is not on and carrying posts, or the transport's own refusal.
     */
    public function post(string $text, string $idempotencyKey): true|Refusal;
}
