<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Where one message stands (docs/design.md MSG-8, MSG-6).
 */
enum MessageState: string
{
    /** Recorded and not yet taken by a transport. */
    case Waiting = 'waiting';

    /** Taken by a transport. */
    case Sent = 'sent';

    /** The transport reported it arrived. */
    case Delivered = 'delivered';

    /** The transport reported it could not be delivered. */
    case Bounced = 'bounced';

    /** The person marked it as unwanted. */
    case Complained = 'complained';

    /** No transport took it. */
    case Failed = 'failed';

    /**
     * Whether a transport took it: sent, or heard of since.
     */
    public function wasTaken(): bool
    {
        return in_array($this, [self::Sent, self::Delivered, self::Bounced, self::Complained], true);
    }
}
