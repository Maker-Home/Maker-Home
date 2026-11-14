<?php

declare(strict_types=1);

namespace App\Services\Queues;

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
use App\Support\PublicId;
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
 * leaves and comes back is new again. One run hands one place at most the posts a setting gives, a post
 * that waits to be tried again among them; past that number it posts one line saying how many more new
 * items came, whose origin is the first of them, and the items it counted are never posted one by one:
 * a later run knows them as those that began no later than that line was made. So a burst of items, a
 * fault logged on every request or an import of many children, is a few posts and not hundreds, and
 * the next run posts nothing twice. Which posts were made is read from the notifications part's own
 * record of messages, for every item of a place at once. The security events queue posts each item to
 * the alert place the system settings name while it has no places of its own (SEC-28, LOG-5), so a host
 * installed as written alerts on them before anyone sets the queue.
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
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private Notifier $notifier,
        private SettingsReader $readSettings,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private MessageRecords $messages,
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
            defaults: [new Wording(Channel::ChatChannel, null, '{queueName}: a new item is waiting. {link}')],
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
            defaults: [new Wording(Channel::ChatChannel, null, '{queueName}: {count} more new items are waiting. {link}')],
            samples: ['queueName' => 'Sample queue', 'count' => '40', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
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
        $most = max(1, $this->readSettings->integer(QueueSettingNames::POSTS_PER_RUN));
        foreach ($this->settings->all() as $queue) {
            [$places, $setAt] = $this->eachItemPlaces($queue);
            if ($places === []) {
                continue;
            }
            $facts = array_values(array_filter($this->items->facts($queue), static fn (QueueFact $fact): bool => $fact->since->getTimestamp() >= $setAt));
            if ($facts === []) {
                continue;
            }
            usort($facts, static fn (QueueFact $one, QueueFact $other): int => $one->since->getTimestamp() <=> $other->since->getTimestamp());
            $values = ['queueName' => $queue->declaration->name, 'link' => $this->link($queue->declaration->key)];
            foreach ($places as $place) {
                $handed += $this->postTo($queue->declaration->key, $place, $facts, $values, $most);
            }
        }

        return $handed;
    }

    /**
     * Where a queue posts each new item, and from when: the places it is set to while it posts each item,
     * from when that was set; or, for the security events queue while it has no places of its own, the
     * alert place, from the first item.
     *
     * @param  QueueInPath  $queue  The queue.
     * @return array{0: list<SharedPlace>, 1: int} The places, and the earliest moment an item may begin to be posted.
     */
    private function eachItemPlaces(QueueInPath $queue): array
    {
        if ($queue->posting->places !== []) {
            return $queue->posting->mode === PostingMode::EachItem && $queue->record !== null
                ? [$queue->posting->places, $queue->record->updated_at->getTimestamp()]
                : [[], 0];
        }
        if ($queue->declaration->key !== QueueKey::SecurityEvents) {
            return [[], 0];
        }
        $transport = PublicId::fromText($this->readSettings->text(SystemSettings::ALERT_TRANSPORT));
        $place = trim($this->readSettings->text(SystemSettings::ALERT_PLACE));

        return $transport instanceof PublicId && $place !== '' ? [[new SharedPlace($transport, $place)], PHP_INT_MIN] : [[], 0];
    }

    /**
     * Post a queue's new items to one place, at most a number of posts this run, and past it the one line
     * that counts the rest.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     * @param  list<QueueFact>  $facts  The items that came since the queue was set to post each, oldest first.
     * @param  array<string, string>  $values  The queue's name and the link to its page.
     * @param  int  $most  The most posts this run hands the place.
     * @return int How many posts the place took.
     */
    private function postTo(QueueKey $queue, SharedPlace $place, array $facts, array $values, int $most): int
    {
        $recipient = Recipient::place($place);
        $origins = [];
        $keys = [];
        foreach ($facts as $index => $fact) {
            $origins[$index] = 'queueItem.'.$queue->value.'.'.$fact->kind->value.'.'.$fact->recordId->value.'.'.$fact->since->getTimestamp();
            $keys[] = MessageDelivery::dedupeKey($origins[$index], self::NEW_ITEM_KEY, $recipient, Channel::ChatChannel);
            $keys[] = MessageDelivery::dedupeKey(self::moreOrigin($origins[$index]), self::MORE_ITEMS_KEY, $recipient, Channel::ChatChannel);
        }
        $recorded = $this->messages->findManyByDedupe($keys);
        $calls = 0;
        $handed = 0;
        $coveredUntil = null;
        $more = [];
        foreach ($facts as $index => $fact) {
            $post = $recorded[MessageDelivery::dedupeKey($origins[$index], self::NEW_ITEM_KEY, $recipient, Channel::ChatChannel)] ?? null;
            if ($post !== null) {
                if ($post->state === MessageState::Waiting && $calls < $most) {
                    $calls++;
                    $handed += $this->handOver(self::NEW_ITEM_KEY, new NotificationTarget($recipient, $values), $origins[$index]);
                }

                continue;
            }
            if ($coveredUntil !== null && $fact->since <= $coveredUntil) {
                continue;
            }
            $line = $recorded[MessageDelivery::dedupeKey(self::moreOrigin($origins[$index]), self::MORE_ITEMS_KEY, $recipient, Channel::ChatChannel)] ?? null;
            if ($line !== null) {
                $coveredUntil = $line->created_at->toDateTimeImmutable();
                if ($line->state === MessageState::Waiting && $calls < $most) {
                    $calls++;
                    $kept = json_decode($line->parameters, true);
                    $count = is_array($kept) && is_string($kept['count'] ?? null) ? $kept['count'] : '';
                    $handed += $this->handOver(self::MORE_ITEMS_KEY, new NotificationTarget($recipient, [...$values, 'count' => $count]), self::moreOrigin($origins[$index]));
                }

                continue;
            }
            if ($calls < $most) {
                $calls++;
                $handed += $this->handOver(self::NEW_ITEM_KEY, new NotificationTarget($recipient, $values), $origins[$index]);
            } else {
                $more[] = $index;
            }
        }
        if ($more !== []) {
            $handed += $this->handOver(self::MORE_ITEMS_KEY, new NotificationTarget($recipient, [...$values, 'count' => (string) count($more)]), self::moreOrigin($origins[$more[0]]));
        }

        return $handed;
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
