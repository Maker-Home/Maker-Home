<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Where the removal of a saved method at its payment company stands (PAY-16, PAY-47): ordered in the
 * transaction that ends the method, sent by a worker, and done once the plugin says the token is gone from
 * the payment company.
 *
 * A removal sent whose answer was lost is sent again, which the plugin answers the same way.
 */
enum PaymentsRemovalState: string
{
    /** Ordered and unsent. */
    case Ordered = 'ordered';

    /** Sent to the plugin, whose answer is unrecorded. */
    case Sending = 'sending';

    /** The token is gone from the payment company. */
    case Done = 'done';
}
