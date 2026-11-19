<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

use App\Enums\Blasts\BlastChannel;

/**
 * How many one channel of a blast would go to if it were sent now (docs/design.md MSG-4): the same count
 * its preview gives, worked out when asked.
 */
final readonly class BlastRecipientCount
{
    /**
     * @param  BlastChannel  $channel  The channel.
     * @param  int  $recipients  How many it would go to now on the channel: addresses for email, numbers for text, places for a chat channel.
     */
    public function __construct(
        public BlastChannel $channel,
        public int $recipients,
    ) {}
}
