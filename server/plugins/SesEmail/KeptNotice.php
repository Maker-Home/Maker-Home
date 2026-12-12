<?php

declare(strict_types=1);

namespace Plugins\SesEmail;

use App\Contracts\Capabilities\IncomingWebhook;

/**
 * What is kept of a notice Amazon's notice service posted (docs/design.md INT-9, LOG-3): the whole body. A
 * notice carries no payment and nothing of a card, and a subscription confirmation is read whole when it
 * is asked back, so nothing of it is left out; the system keeps it encrypted.
 */
final readonly class KeptNotice
{
    /**
     * What is kept of a notice: its body, whole.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    public static function of(IncomingWebhook $call): string
    {
        return $call->body;
    }
}
