<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Where the removal of a saved method at its payment company stands (docs/design.md PAY-16, PAY-47): ordered in
 * the transaction that ends the method, sent by a worker, and done once the plugin says the payment company no longer
 * holds the token. A removal sent whose answer was lost is sent again, which the plugin answers the
 * same way.
 */
enum PaymentsRemovalState: string
{
    /** Ordered and not yet sent. */
    case Ordered = 'ordered';

    /** Sent to the plugin, whose answer is not yet recorded. */
    case Sending = 'sending';

    /** The payment company no longer holds the token. */
    case Done = 'done';
}
