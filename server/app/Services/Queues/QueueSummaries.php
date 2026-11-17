<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Enums\Notifications\Timing;
use App\Enums\Queues\PostingMode;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueSettingNames;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Posts each queue's daily summary, or each of its new items, to the admin channels it is set to
 * (docs/design.md QUE-4, SLK-6, SLK-9), through the notifications part, which hands it to the message
 * transport the plugin registry gives for each place.
 *
 * A summary says the queue's name and how many items it has, and nothing about any person. A queue with
 * no items posts nothing. A queue whose declaration names its own summary posts that in place of this
 * line, with the values the summary works out for the day, and nothing on a day it has nothing to say. Each post's origin is the queue and the organization's day, and the
 * notifications part sends one origin to one place once, so a second run on the same day posts nothing
 * more, and the next day posts again. The summaries run every hour for that reason: a place that could
 * not take today's summary has it handed over again by a later run of the same day, and a place that
 * cannot take a post never stops the posts to the others.
 *
 * A queue set to post each item posts the queue's name and that an item is waiting, and nothing about
 * the item or a person, once for each item that came since its place began to be posted each item: the
 * origin is the queue, the item and the moment its fact began, so a run that comes again posts nothing
 * more, and an item that leaves and comes back is new again. One run hands one place at most the posts
 * a setting gives, a post or a line that waits to be tried again among them; past that number it posts
 * one line saying how many more new items came, and the items it counted are never posted one by one.
 * Which items a line counted, and which were waiting when a place began to be posted each item, is
 * recorded item by item ({@see CountedQueueItems}) and never inferred from a time, so an item whose fact
 * began before a line and that reached the queue after it is posted, and the next run posts nothing
 * twice. Which posts were made is read from the notifications part's own record of messages, in chunks.
 * Where a queue posts each item is {@see QueueSettings::eachItemPlaces()}: the security events queue
 * starts posting each item to the alert place the system settings name (SEC-28, LOG-5), so a host
 * installed as written alerts on them before anyone sets the queue, and a queue set to post nothing
 * posts nothing. Two runs of either job never work at once; each holds a claim on the database
 * connection, which goes when the run ends or its process dies.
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

    /** The key of the line that says how many more new items came than one run posts. */
    public const string MORE_ITEMS_KEY = 'queues.moreItems';

    /** The path of a queue's page at the frontend, before the queue's key. */
    public const string QUEUE_PAGE_PATH = '/admin/queues/';

    /** The claim a run of the posts of new items holds while it works. */
    public const string NEW_ITEMS_LOCK = 'queues.postNewItems';

    /** The claim a run of the daily summaries holds while it works. */
    public const string SUMMARIES_LOCK = 'queues.postSummaries';

    /** The most fingerprints one read of the recorded posts asks for. */
    private const int READ_CHUNK = 1000;

    /** The made-up link a preview and a test send show. */
    private const string SAMPLE_LINK = 'https://members.example.org/admin/queues/sampleQueue';

    /**
     * @param  QueueSettings  $settings  The queues and where each posts.
     * @param  QueueItems  $items  Counts each queue's items.
     * @param  Notifier  $notifier  Sends the posts.
     * @param  SettingsReader  $readSettings  The organization's time zone and the frontend's address.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says a post waits.
     * @param  MessageRecords  $messages  Which posts were made, and whether each waits.
     * @param  CountedQueueItems  $counted  Which items were told of without a post of their own.
     * @param  NamedLock  $locks  Keeps two runs apart.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private Notifier $notifier,
        private SettingsReader $readSettings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private MessageRecords $messages,
        private CountedQueueItems $counted,
        private NamedLock $locks,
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
            defaults: [Wording::short('{queueName}: {count} waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'count' => '3', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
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
            defaults: [Wording::short('{queueName}: a new item is waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * The line that says how many more new items came than one run posts, as the catalogue of
     * notifications holds it: to a shared place, at once, by this part, caused by no hook.
     */
    public static function moreItemsNotification(): NotificationEntry
    {
        return new NotificationEntry(
            key: self::MORE_ITEMS_KEY,
            hook: null,
            receivers: null,
            audience: Audience::Channel,
            channels: [Channel::ChatChannel],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short('{queueName}: {count} more new items are waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'count' => '40', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * Post each item that came since its place began to be posted each item, once. Two runs never work at
     * once: a run that finds another at work ends at once and posts nothing, and the claim goes when the
     * run ends or its process dies. A queue whose items or records cannot be read is logged and stops no
     * other queue.
     *
     * @return int How many posts places took; one handed before sends nothing again, and one that cannot
     *             be taken now is not counted and is handed again by the next run.
     */
    public function postNewItems(): int
    {
        if (! $this->locks->takeForSession(self::NEW_ITEMS_LOCK, 0.0)) {
            $this->log->info('Another run is posting queue items; this one posts nothing', ['lock' => self::NEW_ITEMS_LOCK]);

            return 0;
        }
        try {
            $handed = 0;
            $most = max(1, $this->readSettings->integer(QueueSettingNames::POSTS_PER_RUN));
            foreach ($this->settings->all() as $queue) {
                try {
                    $handed += $this->postQueue($queue, $most);
                } catch (\Throwable $failure) {
                    $this->log->error('A queue\'s new items could not be posted; the other queues are posted', ['queueKey' => $queue->declaration->key->value, 'exception' => $failure]);
                }
            }

            return $handed;
        } finally {
            $this->locks->releaseSession(self::NEW_ITEMS_LOCK);
        }
    }

    /**
     * Post one queue's new items to each place it posts each item to.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  int  $most  The most posts this run hands one place.
     * @return int How many posts places took.
     */
    private function postQueue(QueueInPath $queue, int $most): int
    {
        $places = $this->settings->eachItemPlaces($queue);
        if ($places === []) {
            return 0;
        }
        $facts = $this->items->facts($queue);
        usort($facts, static fn (QueueFact $one, QueueFact $other): int => $one->since->getTimestamp() <=> $other->since->getTimestamp());
        $values = ['queueName' => $queue->declaration->name, 'link' => $this->link($queue->declaration->key)];
        $handed = 0;
        foreach ($places as $place) {
            $handed += $this->postTo($queue->declaration->key, $place, $facts, $values, $most);
        }

        return $handed;
    }

    /**
     * Post a queue's new items to one place, at most a number of posts this run, and past it the one line
     * that counts the rest. An item is skipped only for its own post or its own row of
     * {@see CountedQueueItems}; a line is handed again while its message is missing or waits. The items a
     * line counts are recorded against it before it is handed over, so a run that dies between the two
     * leaves the line for the next run to hand.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     * @param  list<QueueFact>  $facts  Every item of the queue now, oldest first.
     * @param  array<string, string>  $values  The queue's name and the link to its page.
     * @param  int  $most  The most posts this run hands the place.
     * @return int How many posts the place took.
     */
    private function postTo(QueueKey $queue, SharedPlace $place, array $facts, array $values, int $most): int
    {
        $recipient = Recipient::place($place);
        $origins = array_map(static fn (QueueFact $fact): string => CountedQueueItems::itemOrigin($queue, $fact), $facts);
        $counted = $this->counted->at($queue, $place);
        $gone = array_values(array_diff(array_keys($counted), $origins));
        if ($gone !== []) {
            $this->counted->forget($queue, $place, $gone);
            $counted = array_diff_key($counted, array_flip($gone));
        }
        $lines = [];
        foreach ($counted as $lineOrigin) {
            if ($lineOrigin !== null) {
                $lines[$lineOrigin] = ($lines[$lineOrigin] ?? 0) + 1;
            }
        }
        $keys = array_map(static fn (string $line): string => self::lineKey($line, $recipient), array_keys($lines));
        foreach ($origins as $origin) {
            if (! array_key_exists($origin, $counted)) {
                $keys[] = self::itemKey($origin, $recipient);
            }
        }
        $recorded = [];
        foreach (array_chunk($keys, self::READ_CHUNK) as $chunk) {
            $recorded += $this->messages->findManyByDedupe($chunk);
        }

        $calls = 0;
        $handed = 0;
        foreach ($lines as $lineOrigin => $count) {
            $line = $recorded[self::lineKey($lineOrigin, $recipient)] ?? null;
            if (($line === null || $line->state === MessageState::Waiting) && $calls < $most) {
                $calls++;
                $kept = $line === null ? null : json_decode($line->parameters, true);
                $said = is_array($kept) && is_string($kept['count'] ?? null) ? $kept['count'] : (string) $count;
                $handed += $this->handOver(self::MORE_ITEMS_KEY, new NotificationTarget($recipient, [...$values, 'count' => $said]), $lineOrigin);
            }
        }
        $more = [];
        foreach ($origins as $origin) {
            if (array_key_exists($origin, $counted)) {
                continue;
            }
            $post = $recorded[self::itemKey($origin, $recipient)] ?? null;
            if ($post !== null && $post->state !== MessageState::Waiting) {
                continue;
            }
            if ($calls < $most) {
                $calls++;
                $handed += $this->handOver(self::NEW_ITEM_KEY, new NotificationTarget($recipient, $values), $origin);
            } elseif ($post === null) {
                $more[] = $origin;
            }
        }
        if ($more !== []) {
            $lineOrigin = self::moreOrigin($more[0]);
            $this->counted->record($queue, $place, $more, $lineOrigin);
            $handed += $this->handOver(self::MORE_ITEMS_KEY, new NotificationTarget($recipient, [...$values, 'count' => (string) count($more)]), $lineOrigin);
        }

        return $handed;
    }

    /**
     * The fingerprint of an item's own post to a place.
     *
     * @param  string  $origin  The item's origin.
     * @param  Recipient  $recipient  The place.
     */
    private static function itemKey(string $origin, Recipient $recipient): string
    {
        return MessageDelivery::dedupeKey($origin, self::NEW_ITEM_KEY, $recipient, Channel::ChatChannel);
    }

    /**
     * The fingerprint of a line's post to a place.
     *
     * @param  string  $lineOrigin  The line's origin.
     * @param  Recipient  $recipient  The place.
     */
    private static function lineKey(string $lineOrigin, Recipient $recipient): string
    {
        return MessageDelivery::dedupeKey($lineOrigin, self::MORE_ITEMS_KEY, $recipient, Channel::ChatChannel);
    }

    /**
     * The origin of the line that counts the items past one run's number, named for the first of them.
     *
     * @param  string  $firstOrigin  The origin the first item past the number would be posted with.
     */
    private static function moreOrigin(string $firstOrigin): string
    {
        return 'queueItemsMore.'.$firstOrigin;
    }

    /**
     * Post every summary due today. A run that finds another at work ends at once and posts nothing.
     *
     * @return int How many places took a summary; a place already posted to today is handed it again
     *             and the notifications part sends nothing, and one that cannot take it now is not
     *             counted and is handed today's again by a later run.
     */
    public function post(): int
    {
        if (! $this->locks->takeForSession(self::SUMMARIES_LOCK, 0.0)) {
            $this->log->info('Another run is posting the queues\' summaries; this one posts nothing', ['lock' => self::SUMMARIES_LOCK]);

            return 0;
        }
        try {
            $day = CarbonImmutable::instance($this->clock->now())->setTimezone($this->zone())->format('Y-m-d');
            $handed = 0;
            foreach ($this->settings->all() as $queue) {
                if ($queue->posting->mode !== PostingMode::DailySummary || $queue->posting->places === []) {
                    continue;
                }
                $own = $queue->declaration->summary();
                if ($own === null) {
                    $key = self::NOTIFICATION_KEY;
                    $count = $this->items->summary($queue)->count;
                    $parameters = $count === 0 ? null : ['queueName' => $queue->declaration->name, 'count' => (string) $count];
                } else {
                    $key = $own->notificationKey();
                    $parameters = $own->values($day);
                }
                if ($parameters === null) {
                    continue;
                }
                $parameters['link'] = $this->link($queue->declaration->key);
                foreach ($queue->posting->places as $place) {
                    $handed += $this->handOver($key, new NotificationTarget(Recipient::place($place), $parameters), 'queueSummary.'.$queue->declaration->key->value.'.'.$day);
                }
            }

            return $handed;
        } finally {
            $this->locks->releaseSession(self::SUMMARIES_LOCK);
        }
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
