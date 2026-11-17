<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

use App\Enums\Blasts\BlastChannel;

/**
 * One channel's message of a blast as it will arrive, and how many it would go to now (docs/design.md
 * MSG-4, MSG-5): the words as written, with what the system adds to them, and in an email's place of the
 * link each recipient is given of their own, a sentence that says so.
 */
final readonly class BlastPreviewMessage
{
    /**
     * @param  BlastChannel  $channel  The channel.
     * @param  ?string  $subject  The subject, for email; null for any other channel, and while the long version is not written.
     * @param  ?string  $body  The text as it will arrive; null while the version the channel carries is not written.
     * @param  int  $recipients  How many it would go to now on the channel, worked out when asked.
     */
    public function __construct(
        public BlastChannel $channel,
        public ?string $subject,
        public ?string $body,
        public int $recipients,
    ) {}
}
