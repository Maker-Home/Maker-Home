<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Channel;
use App\ApiClient\MessageRecord;
use App\ApiClient\MessageSource;
use App\ApiClient\MessageState;

/**
 * The words of the messages a person was sent (docs/design.md MSG-8, ADM-2): where one came from, its channel,
 * where it stands, its notification and who it is from, as the lists of messages and a message's window say
 * them. A value the frontend has no words for yet is said by its own words ({@see Words::of()}).
 */
final readonly class MessageWords
{
    /** The values of the source filter of Class messages: a thread's messages, either side. */
    public const string CLASS_MESSAGES = 'instructor,student';

    /** The values of the status filter of Not delivered. */
    public const string NOT_DELIVERED = 'bounced,complained,failed';

    /**
     * The choices of the source filter: each source, and Class messages, both sides of a thread.
     *
     * @return array<string, string>
     */
    public static function sources(): array
    {
        $sources = [];
        foreach (MessageSource::cases() as $source) {
            $sources[$source->value] = self::source($source);
        }

        return [...$sources, self::CLASS_MESSAGES => 'Class messages'];
    }

    /**
     * The choices of the channel filter: each a message to a person can go by, a post to a shared place being
     * no message to a person.
     *
     * @return array<string, string>
     */
    public static function channels(): array
    {
        $channels = [];
        foreach (Channel::cases() as $channel) {
            if ($channel !== Channel::ChatChannel) {
                $channels[$channel->value] = self::channel($channel);
            }
        }

        return $channels;
    }

    /**
     * The choices of the status filter: each status, and Not delivered, the three that did not arrive.
     *
     * @return array<string, string>
     */
    public static function states(): array
    {
        $states = [];
        foreach (MessageState::cases() as $state) {
            $states[$state->value] = self::state($state);
        }

        return [...$states, self::NOT_DELIVERED => 'Not delivered'];
    }

    /**
     * Where a message came from.
     *
     * @param  MessageSource|string  $source  The source.
     */
    public static function source(MessageSource|string $source): string
    {
        return match ($source) {
            MessageSource::System => 'System',
            MessageSource::Instructor => 'Instructor',
            MessageSource::Student => 'Student',
            MessageSource::Admin => 'Admin',
            MessageSource::Broadcast => 'Broadcast',
            default => Words::of($source),
        };
    }

    /**
     * A message's channel.
     *
     * @param  Channel|string  $channel  The channel.
     */
    public static function channel(Channel|string $channel): string
    {
        return match ($channel) {
            Channel::Email => 'Email',
            Channel::ChatDirectMessage => 'Chat message',
            Channel::ChatChannel => 'Chat channel',
            Channel::Text => 'Text message',
            default => Words::of($channel),
        };
    }

    /**
     * Where a message stands.
     *
     * @param  MessageState|string  $state  The status.
     */
    public static function state(MessageState|string $state): string
    {
        return match ($state) {
            MessageState::Waiting => 'Waiting',
            MessageState::Complained => 'Marked as spam',
            MessageState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * A notification, by its key.
     *
     * @param  string  $key  The notification's key.
     */
    public static function notice(string $key): string
    {
        return match ($key) {
            'person.messageFromAdmin' => 'Message from an admin',
            'registration.messageFromStudent' => 'Message from a student',
            'registration.messageFromInstructor' => 'Message from an instructor',
            default => Words::of(str_replace(['.', '_'], ' ', $key)),
        };
    }

    /**
     * What a message is called where it has no subject: its notification's words, or the broadcast's name.
     *
     * @param  MessageRecord  $message  The message.
     */
    public static function title(MessageRecord $message): string
    {
        return match (true) {
            $message->subject !== null && $message->subject !== '' => $message->subject,
            $message->broadcast !== null => $message->broadcast->name,
            $message->notificationKey !== null => self::notice($message->notificationKey),
            default => 'Message',
        };
    }

    /**
     * Who a message is from where it names no person: the integration key's name, the sender's words, or
     * System.
     *
     * @param  MessageRecord  $message  The message.
     */
    public static function fromWords(MessageRecord $message): string
    {
        return $message->fromIntegrationKey->name ?? $message->sender ?? 'System';
    }
}
