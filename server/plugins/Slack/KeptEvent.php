<?php

declare(strict_types=1);

namespace Plugins\Slack;

use App\Contracts\Capabilities\IncomingWebhook;

/**
 * What is kept of a call Slack posted (docs/design.md INT-9, LOG-3): the whole body. A call of Slack's
 * Events API carries no payment and nothing of a card, and its processing reads the event as Slack sent
 * it, so nothing of it is left out; the system keeps it encrypted.
 */
final readonly class KeptEvent
{
    /**
     * What is kept of a call: its body, whole.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    public static function of(IncomingWebhook $call): string
    {
        return $call->body;
    }
}
