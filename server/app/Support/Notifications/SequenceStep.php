<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;

/**
 * One step of a sequence (docs/design.md NTF-4, PAY-23): how many days after the sequence started it is
 * due, the notification it sends, and the channels it may go on, in the order they are tried, some of
 * that notification's own. A later step may go on more channels than an earlier one, so the sequence
 * widens as it goes. As a structured setting holds it: `{"afterDays": 3, "notification": "a.key",
 * "channels": ["email", "text"]}`.
 */
final readonly class SequenceStep
{
    /**
     * @param  int  $afterDays  The days after the start it is due, 0 for at once.
     * @param  string  $notificationKey  The notification it sends.
     * @param  list<Channel>  $channels  The channels it may go on, in their order.
     */
    public function __construct(
        public int $afterDays,
        public string $notificationKey,
        public array $channels,
    ) {}

    /**
     * The step as the setting holds it.
     *
     * @return array{afterDays: int, notification: string, channels: list<string>}
     */
    public function toSetting(): array
    {
        return [
            'afterDays' => $this->afterDays,
            'notification' => $this->notificationKey,
            'channels' => array_map(static fn (Channel $channel): string => $channel->value, $this->channels),
        ];
    }

    /**
     * A step read from the setting; what is wrong with it where it is not one.
     *
     * @param  array<array-key, mixed>|scalar|null  $value  One item of the setting's list, as stored: any JSON value, an object of the three fields where it is a step.
     */
    public static function fromSetting(mixed $value): self|string
    {
        $keys = is_array($value) ? array_keys($value) : [];
        sort($keys);
        if (! is_array($value) || $keys !== ['afterDays', 'channels', 'notification']) {
            return 'A step is an object of afterDays, notification and channels, in any order, and nothing else.';
        }
        if (! is_int($value['afterDays']) || $value['afterDays'] < 0 || $value['afterDays'] > NotificationSequence::MOST_DAYS) {
            return 'A step\'s afterDays is a whole number from 0 to '.NotificationSequence::MOST_DAYS.'.';
        }
        if (! is_string($value['notification']) || preg_match(NotificationEntry::KEY_PATTERN, $value['notification']) !== 1) {
            return 'A step\'s notification is a notification\'s key.';
        }
        if (! is_array($value['channels']) || ! array_is_list($value['channels']) || $value['channels'] === []) {
            return 'A step goes on at least one channel.';
        }
        $channels = [];
        foreach ($value['channels'] as $named) {
            $channel = is_string($named) ? Channel::tryFrom($named) : null;
            if ($channel === null || in_array($channel, $channels, true)) {
                return 'A step names each of its channels once, each a channel a notification goes on.';
            }
            $channels[] = $channel;
        }

        return new self($value['afterDays'], $value['notification'], $channels);
    }
}
