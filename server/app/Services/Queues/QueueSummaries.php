<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\Queues\PostingMode;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Posts each queue's daily summary to the admin channels it is set to (docs/design.md QUE-4, SLK-6,
 * SLK-9), through the notifications part, which hands it to the message transport the provider
 * registry gives for each place.
 *
 * A summary says the queue's name and how many items it has, and nothing about any person. A queue with
 * no items posts nothing. Each post's origin is the queue and the organization's day, and the
 * notifications part sends one origin to one place once, so a second run on the same day posts nothing
 * more, and the next day posts again.
 */
final readonly class QueueSummaries
{
    /** The key of the summary in the catalogue of notifications. */
    public const string NOTIFICATION_KEY = 'queues.dailySummary';

    /**
     * @param  QueueSettings  $settings  The queues and where each posts.
     * @param  QueueItems  $items  Counts each queue's items.
     * @param  Notifier  $notifier  Sends the posts.
     * @param  SettingsReader  $readSettings  The organization's time zone.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private Notifier $notifier,
        private SettingsReader $readSettings,
        private ClockInterface $clock,
    ) {}

    /**
     * The summary as the catalogue of notifications holds it: a post to a shared place, sent by this part
     * and caused by no hook.
     */
    public static function notification(): NotificationEntry
    {
        return new NotificationEntry(
            key: self::NOTIFICATION_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::DailySummary,
            defaults: [new Wording(Channel::ChatChannel, null, '{queueName}: {count} waiting.')],
            samples: ['queueName' => 'Sample queue', 'count' => '3'],
        );
    }

    /**
     * Post every summary due today.
     *
     * @return int How many places were handed a summary; a place already posted to today is handed it
     *             again and the notifications part sends nothing.
     */
    public function post(): int
    {
        $day = CarbonImmutable::instance($this->clock->now())->setTimezone($this->zone())->format('Y-m-d');
        $handed = 0;
        foreach ($this->settings->all() as $queue) {
            if ($queue->posting->mode !== PostingMode::DailySummary || $queue->posting->places === []) {
                continue;
            }
            $count = $this->items->count($queue);
            if ($count === 0) {
                continue;
            }
            $parameters = ['queueName' => $queue->declaration->name, 'count' => (string) $count];
            foreach ($queue->posting->places as $place) {
                $this->notifier->send(self::NOTIFICATION_KEY, new NotificationTarget(Recipient::place($place), $parameters), 'queueSummary.'.$queue->declaration->key->value.'.'.$day);
                $handed++;
            }
        }

        return $handed;
    }

    /**
     * The organization's time zone, which decides where one day ends.
     */
    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->readSettings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
