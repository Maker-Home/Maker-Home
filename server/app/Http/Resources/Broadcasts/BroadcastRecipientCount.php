<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;

/**
 * How many one channel of a broadcast would go to if it were sent now (docs/design.md MSG-4): the same count
 * its preview gives, worked out when asked.
 */
final readonly class BroadcastRecipientCount
{
    /**
     * @param  BroadcastChannel  $channel  The channel.
     * @param  int  $recipients  How many it would go to now on the channel: addresses for email, numbers for text, places for a chat channel.
     */
    public function __construct(
        public BroadcastChannel $channel,
        public int $recipients,
    ) {}
}
