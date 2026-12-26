<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Notifications\Channel;
use App\Support\Contract\Example;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * A notification's short version, as the API gives it (NTF-1): the body alone that a
 * chat message is made from, to one person or to a destination, with the notification's channels that
 * carry it.
 */
#[Example(['body' => 'Registered: {{session.title}}, {{session.startsAt}}.', 'channels' => ['chatDirectMessage']])]
final readonly class NotificationShortVersion
{
    /**
     * @param  string  $body  The body.
     * @param  list<Channel>  $channels  The notification's channels that carry the short version, in the order they are tried.
     */
    public function __construct(
        public string $body,
        public array $channels,
    ) {}

    /**
     * The answer for a notification's short version.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Wording  $wording  Its short version.
     */
    public static function of(NotificationEntry $entry, Wording $wording): self
    {
        return new self($wording->body, $entry->channelsCarrying($wording->version));
    }
}
