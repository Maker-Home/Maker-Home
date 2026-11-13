<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Notifications\Channel;

/**
 * A notification as it would be sent on one channel, filled in with made-up facts (docs/design.md
 * NTF-1). The body is the text a transport is handed.
 */
final readonly class NotificationPreview
{
    /**
     * @param  Channel  $channel  The channel.
     * @param  ?string  $subject  The subject, on a channel that has one.
     * @param  string  $body  The body.
     */
    public function __construct(
        public Channel $channel,
        public ?string $subject,
        public string $body,
    ) {}
}
