<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Notifications\Channel;
use App\Support\Contract\Example;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * A notification's long version, as the API gives it (NTF-1): the subject and the
 * body an email is made from, with the notification's channels that carry it.
 */
#[Example(['subject' => 'You are registered for {{session.title}}', 'body' => 'You are registered for {{session.title}} on {{session.startsAt}}.', 'channels' => ['email']])]
final readonly class NotificationLongVersion
{
    /**
     * @param  string  $subject  The subject line, never blank.
     * @param  string  $body  The body.
     * @param  list<Channel>  $channels  The notification's channels that carry the long version, in the order they are tried.
     */
    public function __construct(
        public string $subject,
        public string $body,
        public array $channels,
    ) {}

    /**
     * The answer for a notification's long version.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Wording  $wording  Its long version, which has a subject.
     */
    public static function of(NotificationEntry $entry, Wording $wording): self
    {
        return new self((string) $wording->subject, $wording->body, $entry->channelsCarrying($wording->version));
    }
}
