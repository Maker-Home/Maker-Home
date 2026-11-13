<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Notifications\Channel;
use App\Support\Notifications\Wording;

/**
 * A notification's wording on one channel, as the API gives it (docs/design.md NTF-1).
 */
final readonly class NotificationWording
{
    /**
     * @param  Channel  $channel  The channel.
     * @param  ?string  $subject  The subject line, on a channel that has one.
     * @param  string  $body  The body.
     */
    public function __construct(
        public Channel $channel,
        public ?string $subject,
        public string $body,
    ) {}

    /**
     * The answer for a wording.
     *
     * @param  Wording  $wording  The wording.
     */
    public static function of(Wording $wording): self
    {
        return new self($wording->channel, $wording->subject, $wording->body);
    }
}
