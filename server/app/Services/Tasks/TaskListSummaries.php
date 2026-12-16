<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Enums\Notifications\Timing;
use App\Enums\Tasks\PostingMode;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Posts each task list's daily summary, or each of its new tasks, to the admin channels it is set to
 * (docs/design.md QUE-4, SLK-6, SLK-9), through the notifications part, which hands it to the message
 * transport the plugin registry gives for each destination.
 *
 * A summary says the task list's name and how many tasks it has, and nothing about any person. A task list with
 * no tasks posts nothing. A task list whose declaration names its own summary posts that in place of this
 * line, with the values the summary works out for the day, and nothing on a day it has nothing to say. Each post's origin is the task list and the organization's day, and the
 * notifications part sends one origin to one destination once, so a second run on the same day posts nothing
 * more, and the next day posts again. The summaries run every hour for that reason: a destination that could
 * not take today's summary has it handed over again by a later run of the same day, and a destination that
 * cannot take a post never stops the posts to the others.
 *
 * A task list set to post each task posts the task list's name and that a task is waiting, and nothing about
 * the task or a person, once for each task that came since its destination began to be posted each task: the
 * origin is the task list, the task and the moment its fact began, so a run that comes again posts nothing
 * more, and a task that leaves and comes back is new again. One run hands one destination at most the posts
 * a setting gives, a post or a line that waits to be tried again among them; past that number it posts
 * one line saying how many more new tasks came, and the tasks it counted are never posted one by one.
 * Which tasks a line counted, and which were waiting when a destination began to be posted each task, is
 * recorded task by task ({@see CountedTasks}) and never inferred from a time, so a task whose fact
 * began before a line and that reached the task list after it is posted, and the next run posts nothing
 * twice. Which posts were made is read from the notifications part's own record of messages, in chunks.
 * Where a task list posts each task is {@see TaskListSettings::eachItemDestinations()}: the security events task list
 * starts posting each task to the alert destination the system settings name (SEC-28, LOG-5), so a host
 * installed as written alerts on them before anyone sets the task list, and a task list set to post nothing
 * posts nothing. Two runs of either job never work at once; each holds a claim on the database
 * connection, which goes when the run ends or its process dies.
 *
 * Each post ends with a link to the task list's page at the frontend (SLK-8): it carries no authority, so
 * whoever opens it signs in and acts under their own permission. It is the first-party frontend's origin
 * and the reference frontend's path to the task list; while no first-party frontend is registered the
 * post carries no link.
 */
final readonly class TaskListSummaries
{
    /** The key of the summary in the catalogue of notifications. */
    public const string NOTIFICATION_KEY = 'tasks.dailySummary';

    /** The key of the post of one new task in the catalogue of notifications. */
    public const string NEW_ITEM_KEY = 'tasks.newTask';

    /** The key of the line that says how many more new tasks came than one run posts. */
    public const string MORE_ITEMS_KEY = 'tasks.moreTasks';

    /** The path of a task list's page at the frontend, before the task list's key. */
    public const string TASK_LIST_PAGE_PATH = FrontendPaths::ADMIN_TASK_LIST;

    /** The claim a run of the posts of new tasks holds while it works. */
    public const string NEW_ITEMS_LOCK = 'tasks.postNewTasks';

    /** The claim a run of the daily summaries holds while it works. */
    public const string SUMMARIES_LOCK = 'tasks.postSummaries';

    /** The most fingerprints one read of the recorded posts asks for. */
    private const int READ_CHUNK = 1000;

    /** The made-up link a preview and a test send show. */
    private const string SAMPLE_LINK = 'https://members.example.org/admin/task-lists/sampleList';

    /**
     * @param  TaskListSettings  $settings  The task lists and where each posts.
     * @param  Tasks  $items  Counts each task list's tasks.
     * @param  Notifier  $notifier  Sends the posts.
     * @param  SettingsReader  $readSettings  The organization's time zone.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says a post waits.
     * @param  MessageRecords  $messages  Which posts were made, and whether each waits.
     * @param  CountedTasks  $counted  Which tasks were told of without a post of their own.
     * @param  NamedLock  $locks  Keeps two runs apart.
     */
    public function __construct(
        private TaskListSettings $settings,
        private Tasks $items,
        private Notifier $notifier,
        private SettingsReader $readSettings,
        private FrontendHome $frontendHome,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private MessageRecords $messages,
        private CountedTasks $counted,
        private NamedLock $locks,
    ) {}

    /**
     * The summary as the catalogue of notifications holds it: a post to a destination, sent by this part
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
            defaults: [Wording::short('{taskListName}: {count} waiting. {link}')],
            samples: ['taskListName' => 'Sample list', 'count' => '3', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * The post of one new task as the catalogue of notifications holds it: to a destination, at once, by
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
            defaults: [Wording::short('{taskListName}: a new task is waiting. {link}')],
            samples: ['taskListName' => 'Sample list', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * The line that says how many more new tasks came than one run posts, as the catalogue of
     * notifications holds it: to a destination, at once, by this part, caused by no hook.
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
            defaults: [Wording::short('{taskListName}: {count} more new tasks are waiting. {link}')],
            samples: ['taskListName' => 'Sample list', 'count' => '40', 'link' => self::SAMPLE_LINK],
            handedAgainOnSchedule: true,
        );
    }

    /**
     * Post each task that came since its destination began to be posted each task, once. Two runs never work at
     * once: a run that finds another at work ends at once and posts nothing, and the claim goes when the
     * run ends or its process dies. A task list whose tasks or records cannot be read is logged and stops no
     * other task list.
     *
     * @return int How many posts destinations took; one handed before sends nothing again, and one that cannot
     *             be taken now is not counted and is handed again by the next run.
     */
    public function postNewItems(): int
    {
        if (! $this->locks->acquireForSession(self::NEW_ITEMS_LOCK, 0.0)) {
            $this->log->info('Another run is posting tasks; this one posts nothing', ['lock' => self::NEW_ITEMS_LOCK]);

            return 0;
        }
        try {
            $handed = 0;
            $most = max(1, $this->readSettings->integer(TaskSettingNames::POSTS_PER_RUN));
            foreach ($this->settings->all() as $taskList) {
                try {
                    $handed += $this->postTaskList($taskList, $most);
                } catch (\Throwable $failure) {
                    $this->log->error('A task list\'s new tasks could not be posted; the other lists are posted', ['taskListKey' => $taskList->declaration->key->value, 'exception' => $failure]);
                }
            }

            return $handed;
        } finally {
            $this->locks->releaseForSession(self::NEW_ITEMS_LOCK);
        }
    }

    /**
     * Post one task list's new tasks to each destination it posts each task to.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  int  $most  The most posts this run hands one destination.
     * @return int How many posts destinations took.
     */
    private function postTaskList(TaskListInPath $taskList, int $most): int
    {
        $destinations = $this->settings->eachItemDestinations($taskList);
        if ($destinations === []) {
            return 0;
        }
        $details = $this->items->getDetails($taskList);
        usort($details, static fn (TaskDetails $one, TaskDetails $other): int => $one->since->getTimestamp() <=> $other->since->getTimestamp());
        $values = ['taskListName' => $taskList->declaration->name, 'link' => $this->link($taskList->declaration->key)];
        $handed = 0;
        foreach ($destinations as $destination) {
            $handed += $this->postTo($taskList->declaration->key, $destination, $details, $values, $most);
        }

        return $handed;
    }

    /**
     * Post a task list's new tasks to one destination, at most a number of posts this run, and past it the one line
     * that counts the rest. A task is skipped only for its own post or its own row of
     * {@see CountedTasks}; a line is handed again while its message is missing or waits. The tasks a
     * line counts are recorded against it before it is handed over, so a run that dies between the two
     * leaves the line for the next run to hand.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  TransportDestination  $destination  The destination.
     * @param  list<TaskDetails>  $details  Every task of the task list now, oldest first.
     * @param  array<string, string>  $values  The task list's name and the link to its page.
     * @param  int  $most  The most posts this run hands the destination.
     * @return int How many posts the destination took.
     */
    private function postTo(TaskListKey $taskList, TransportDestination $destination, array $details, array $values, int $most): int
    {
        $recipient = Recipient::destination($destination);
        $origins = array_map(static fn (TaskDetails $detail): string => CountedTasks::itemOrigin($taskList, $detail), $details);
        $counted = $this->counted->at($taskList, $destination);
        $gone = array_values(array_diff(array_keys($counted), $origins));
        if ($gone !== []) {
            $this->counted->forget($taskList, $destination, $gone);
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
            $this->counted->record($taskList, $destination, $more, $lineOrigin);
            $handed += $this->handOver(self::MORE_ITEMS_KEY, new NotificationTarget($recipient, [...$values, 'count' => (string) count($more)]), $lineOrigin);
        }

        return $handed;
    }

    /**
     * The fingerprint of a task's own post to a destination.
     *
     * @param  string  $origin  The task's origin.
     * @param  Recipient  $recipient  The destination.
     */
    private static function itemKey(string $origin, Recipient $recipient): string
    {
        return MessageDelivery::dedupeKey($origin, self::NEW_ITEM_KEY, $recipient, Channel::ChatChannel);
    }

    /**
     * The fingerprint of a line's post to a destination.
     *
     * @param  string  $lineOrigin  The line's origin.
     * @param  Recipient  $recipient  The destination.
     */
    private static function lineKey(string $lineOrigin, Recipient $recipient): string
    {
        return MessageDelivery::dedupeKey($lineOrigin, self::MORE_ITEMS_KEY, $recipient, Channel::ChatChannel);
    }

    /**
     * The origin of the line that counts the tasks past one run's number, named for the first of them.
     *
     * @param  string  $firstOrigin  The origin the first task past the number would be posted with.
     */
    private static function moreOrigin(string $firstOrigin): string
    {
        return 'tasksMore.'.$firstOrigin;
    }

    /**
     * Post every summary due today. A run that finds another at work ends at once and posts nothing.
     *
     * @return int How many destinations took a summary; a destination already posted to today is handed it again
     *             and the notifications part sends nothing, and one that cannot take it now is not
     *             counted and is handed today's again by a later run.
     */
    public function post(): int
    {
        if (! $this->locks->acquireForSession(self::SUMMARIES_LOCK, 0.0)) {
            $this->log->info('Another run is posting the task lists\' summaries; this one posts nothing', ['lock' => self::SUMMARIES_LOCK]);

            return 0;
        }
        try {
            $day = CarbonImmutable::instance($this->clock->now())->setTimezone($this->zone())->format('Y-m-d');
            $handed = 0;
            foreach ($this->settings->all() as $taskList) {
                if ($taskList->posting->mode !== PostingMode::DailySummary || $taskList->posting->destinations === []) {
                    continue;
                }
                $own = $taskList->declaration->summary();
                if ($own === null) {
                    $key = self::NOTIFICATION_KEY;
                    $count = $this->items->summary($taskList)->count;
                    $parameters = $count === 0 ? null : ['taskListName' => $taskList->declaration->name, 'count' => (string) $count];
                } else {
                    $key = $own->notificationKey();
                    $parameters = $own->getValues($day);
                }
                if ($parameters === null) {
                    continue;
                }
                $parameters['link'] = $this->link($taskList->declaration->key);
                foreach ($taskList->posting->destinations as $destination) {
                    $handed += $this->handOver($key, new NotificationTarget(Recipient::destination($destination), $parameters), 'taskListSummary.'.$taskList->declaration->key->value.'.'.$day);
                }
            }

            return $handed;
        } finally {
            $this->locks->releaseForSession(self::SUMMARIES_LOCK);
        }
    }

    /**
     * Hand one post to one destination. A destination that cannot take it now keeps it waiting, and it is handed over
     * again by the next run with the same origin; the run goes on with the other destinations and task lists.
     *
     * @param  string  $key  The notification's key.
     * @param  NotificationTarget  $target  The destination and the values.
     * @param  string  $origin  What makes a repeat a repeat.
     * @return int 1 when the destination took it, 0 when it waits.
     */
    private function handOver(string $key, NotificationTarget $target, string $origin): int
    {
        try {
            $this->notifier->send($key, $target, $origin);
        } catch (MessageNotYetSent) {
            $this->log->warning('A destination could not take a task list\'s post now; it waits for the next run', ['notificationKey' => $key, 'origin' => $origin]);

            return 0;
        }

        return 1;
    }

    /**
     * The link to a task list's page at the frontend; empty while no first-party frontend is registered.
     *
     * @param  TaskListKey  $key  The task list.
     */
    public function link(TaskListKey $key): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to(self::TASK_LIST_PAGE_PATH.$key->value) : '';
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
