<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\Queues\PostingMode;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Posts each queue's daily summary, or each of its new items, to the admin channels it is set to
 * (docs/design.md QUE-4, SLK-6, SLK-9), through the notifications part, which hands it to the message
 * transport the provider registry gives for each place.
 *
 * A summary says the queue's name and how many items it has, and nothing about any person. A queue with
 * no items posts nothing. Each post's origin is the queue and the organization's day, and the
 * notifications part sends one origin to one place once, so a second run on the same day posts nothing
 * more, and the next day posts again. The summaries run every hour for that reason: a place that could
 * not take today's summary has it handed over again by a later run of the same day, and a place that
 * cannot take a post never stops the posts to the others.
 *
 * A queue set to post each item posts the queue's name and that an item is waiting, and nothing about
 * the item or a person, once for each item that came since posting was set: the origin is the queue, the
 * item and the moment its fact began, so a run that comes again posts nothing more, and an item that
 * leaves and comes back is new again.
 *
 * Each post ends with a link to the queue's page at the frontend (SLK-8): it carries no authority, so
 * whoever opens it signs in and acts under their own permission. It is the frontend's address, a setting,
 * and the reference frontend's path to the queue; while no address is set the post carries no link.
 */
final readonly class QueueSummaries
{
    /** The key of the summary in the catalogue of notifications. */
    public const string NOTIFICATION_KEY = 'queues.dailySummary';

    /** The key of the post of one new item in the catalogue of notifications. */
    public const string NEW_ITEM_KEY = 'queues.newItem';

    /** The path of a queue's page at the frontend, before the queue's key. */
    public const string QUEUE_PAGE_PATH = '/admin/queues/';

    /** The made-up link a preview and a test send show. */
    private const string SAMPLE_LINK = 'https://members.example.org/admin/queues/sampleQueue';

    /**
     * @param  QueueSettings  $settings  The queues and where each posts.
     * @param  QueueItems  $items  Counts each queue's items.
     * @param  Notifier  $notifier  Sends the posts.
     * @param  SettingsReader  $readSettings  The organization's time zone and the frontend's address.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says a post waits.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private Notifier $notifier,
        private SettingsReader $readSettings,
        private ClockInterface $clock,
        private LoggerInterface $log,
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
            defaults: [new Wording(Channel::ChatChannel, null, '{queueName}: {count} waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'count' => '3', 'link' => self::SAMPLE_LINK],
        );
    }

    /**
     * The post of one new item as the catalogue of notifications holds it: to a shared place, at once, by
     * this part, caused by no hook.
     */
    public static function newItemNotification(): NotificationEntry
    {
        return new NotificationEntry(
            key: self::NEW_ITEM_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [new Wording(Channel::ChatChannel, null, '{queueName}: a new item is waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'link' => self::SAMPLE_LINK],
        );
    }

    /**
     * Post each item that came since its queue was set to post each item, once.
     *
     * @return int How many places took a post; one handed it before sends nothing again, and one that
     *             cannot take it now is not counted and is handed it again by the next run.
     */
    public function postNewItems(): int
    {
        $handed = 0;
        foreach ($this->settings->all() as $queue) {
            if ($queue->posting->mode !== PostingMode::EachItem || $queue->posting->places === [] || $queue->record === null) {
                continue;
            }
            $setAt = $queue->record->updated_at->getTimestamp();
            foreach ($this->items->facts($queue) as $fact) {
                $since = $fact->since->getTimestamp();
                if ($since < $setAt) {
                    continue;
                }
                $origin = 'queueItem.'.$queue->declaration->key->value.'.'.$fact->kind->value.'.'.$fact->recordId->value.'.'.$since;
                foreach ($queue->posting->places as $place) {
                    $handed += $this->handOver(self::NEW_ITEM_KEY, new NotificationTarget(Recipient::place($place), ['queueName' => $queue->declaration->name, 'link' => $this->link($queue->declaration->key)]), $origin);
                }
            }
        }

        return $handed;
    }

    /**
     * Post every summary due today.
     *
     * @return int How many places took a summary; a place already posted to today is handed it again
     *             and the notifications part sends nothing, and one that cannot take it now is not
     *             counted and is handed today's again by a later run.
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
            $parameters = ['queueName' => $queue->declaration->name, 'count' => (string) $count, 'link' => $this->link($queue->declaration->key)];
            foreach ($queue->posting->places as $place) {
                $handed += $this->handOver(self::NOTIFICATION_KEY, new NotificationTarget(Recipient::place($place), $parameters), 'queueSummary.'.$queue->declaration->key->value.'.'.$day);
            }
        }

        return $handed;
    }

    /**
     * Hand one post to one place. A place that cannot take it now keeps it waiting, and it is handed over
     * again by the next run with the same origin; the run goes on with the other places and queues.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The place and the values.
     * @param  string  $origin  What makes a repeat a repeat.
     * @return int 1 when the place took it, 0 when it waits.
     */
    private function handOver(string $key, NotificationTarget $target, string $origin): int
    {
        try {
            $this->notifier->send($key, $target, $origin);
        } catch (MessageNotYetSent) {
            $this->log->warning('A place could not take a queue\'s post now; it waits for the next run', ['notificationKey' => $key, 'origin' => $origin]);

            return 0;
        }

        return 1;
    }

    /**
     * The link to a queue's page at the frontend; empty while the frontend's address is not set.
     *
     * @param  QueueKey  $key  The queue.
     */
    public function link(QueueKey $key): string
    {
        $address = rtrim($this->readSettings->text(SystemSettings::FRONTEND_ADDRESS), '/');

        return $address === '' ? '' : $address.self::QUEUE_PAGE_PATH.$key->value;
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
