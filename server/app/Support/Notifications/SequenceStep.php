<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;
use Carbon\CarbonImmutable;

/**
 * One step of a sequence (docs/design.md NTF-4, PAY-23): when it is due, the notification it sends, and the
 * channels it may go on, in the order they are tried, some of that notification's own. A later step may go
 * on more channels than an earlier one, so the sequence widens as it goes.
 *
 * A step is due a number of days after the sequence started, or, in a sequence anchored to a day of its
 * record, a number of days before that day, one of the two and never both: a reminder timed from the
 * record's own day, as a calendar's reminder is set some time before its session starts. As a structured
 * setting holds it: `{"afterDays": 3, "notification": "a.key", "channels": ["email", "text"]}`, or
 * `{"beforeDays": 7, ...}` in place of `afterDays`.
 */
final readonly class SequenceStep
{
    /**
     * @param  ?int  $afterDays  The days after the start it is due, 0 for at once; null for a step due before the anchor.
     * @param  string  $notificationKey  The notification it sends.
     * @param  list<Channel>  $channels  The channels it may go on, in their order.
     * @param  ?int  $beforeDays  The days before the sequence's anchor it is due, 0 for on the anchor's day; null
     *                            for a step due after the start.
     *
     * @throws \InvalidArgumentException When it gives both the days after and the days before, or neither.
     */
    public function __construct(
        public ?int $afterDays,
        public string $notificationKey,
        public array $channels,
        public ?int $beforeDays = null,
    ) {
        if (($afterDays === null) === ($beforeDays === null)) {
            throw new \InvalidArgumentException("A step of {$notificationKey} is due either some days after the start or some days before the anchor, one of the two.");
        }
    }

    /**
     * Whether it is due some days before its sequence's anchor.
     */
    public function isBefore(): bool
    {
        return $this->beforeDays !== null;
    }

    /**
     * The moment it is due: its days after the sequence's start, or its days before the sequence's anchor.
     *
     * @param  CarbonImmutable  $startedAt  When the sequence started.
     * @param  ?CarbonImmutable  $anchorAt  The anchor of a sequence anchored to a day of its record; null for one that is not.
     *
     * @throws \LogicException When it is due before an anchor the sequence does not have, which the check of the steps prevents.
     */
    public function dueAt(CarbonImmutable $startedAt, ?CarbonImmutable $anchorAt): CarbonImmutable
    {
        if ($this->beforeDays === null) {
            return $startedAt->addDays($this->afterDays ?? 0);
        }

        return ($anchorAt ?? throw new \LogicException("A step of {$this->notificationKey} is due before an anchor its sequence was not given."))->subDays($this->beforeDays);
    }

    /**
     * The step as the setting holds it.
     *
     * @return array{afterDays?: int, beforeDays?: int, notification: string, channels: list<string>}
     */
    public function toSetting(): array
    {
        return [
            ...($this->beforeDays === null ? ['afterDays' => $this->afterDays ?? 0] : ['beforeDays' => $this->beforeDays]),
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
        if (! is_array($value) || ($keys !== ['afterDays', 'channels', 'notification'] && $keys !== ['beforeDays', 'channels', 'notification'])) {
            return 'A step is an object of afterDays or beforeDays, notification and channels, in any order, and nothing else.';
        }
        $when = array_key_exists('afterDays', $value) ? 'afterDays' : 'beforeDays';
        if (! is_int($value[$when]) || $value[$when] < 0 || $value[$when] > NotificationSequence::MOST_DAYS) {
            return "A step's {$when} is a whole number from 0 to ".NotificationSequence::MOST_DAYS.'.';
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

        return $when === 'afterDays' ? new self($value['afterDays'], $value['notification'], $channels) : new self(null, $value['notification'], $channels, $value['beforeDays']);
    }
}
