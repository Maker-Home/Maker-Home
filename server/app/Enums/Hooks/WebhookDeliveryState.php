<?php

declare(strict_types=1);

namespace App\Enums\Hooks;

/**
 * Where one delivery of a hook to an outgoing webhook stands (docs/design.md INT-8).
 */
enum WebhookDeliveryState: string
{
    /** It has yet to be sent, or is to be tried again. */
    case Waiting = 'waiting';

    /** The address answered with a status in the 200s. */
    case Delivered = 'delivered';

    /** Every try failed, or its subscription was removed; a person can replay it. */
    case Failed = 'failed';
}
