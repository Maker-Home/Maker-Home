<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Support\Contract\Example;

/**
 * What came of a broadcast's send on one channel, as the API gives it (MSG-4, MSG-8): counted
 * when asked from its messages and never kept. Before the send starts every count is 0. A test is counted
 * nowhere.
 */
#[Example(['channel' => 'email', 'recipients' => 412, 'waiting' => 0, 'sent' => 409, 'delivered' => 401, 'bounced' => 5, 'complained' => 1, 'failed' => 3, 'unsubscribed' => 2])]
final readonly class BroadcastChannelResults
{
    /**
     * @param  BroadcastChannel  $channel  The channel.
     * @param  int  $recipients  How many the send goes to on it, worked out once when it started.
     * @param  int  $waiting  How many of those are not handed over yet.
     * @param  int  $sent  How many a transport took, those since delivered, bounced or complained of included.
     * @param  int  $delivered  How many the transport reported delivered.
     * @param  int  $bounced  How many the transport reported bounced.
     * @param  int  $complained  How many the recipient reported as unwanted.
     * @param  int  $failed  How many were not handed over and will not be: refused, not to go after all, or stopped by a cancel.
     * @param  ?int  $unsubscribed  For email, how many addresses unsubscribed from a link the broadcast's emails carried; null for any other channel.
     */
    public function __construct(
        public BroadcastChannel $channel,
        public int $recipients,
        public int $waiting,
        public int $sent,
        public int $delivered,
        public int $bounced,
        public int $complained,
        public int $failed,
        public ?int $unsubscribed,
    ) {}
}
