<?php

declare(strict_types=1);

namespace App\Enums\Broadcasts;

/**
 * Where a broadcast stands (docs/design.md MSG-4): worked out from when its send was ordered, started,
 * finished or canceled, and never kept.
 */
enum BroadcastStatus: string
{
    /** Being written: no send is ordered, so it can still be changed. */
    case Draft = 'draft';

    /** A send is ordered for a time that has not come, or is just starting. */
    case Scheduled = 'scheduled';

    /** The send started and is under way. */
    case Sending = 'sending';

    /** The send finished: every recipient's message was handed over or failed. */
    case Sent = 'sent';

    /** The send was canceled once it had started, and the rest of it was not sent. */
    case Canceled = 'canceled';
}
