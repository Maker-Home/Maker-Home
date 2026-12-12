<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\Tasks\PostingMode;
use App\Jobs\Tasks\PostNewTasks;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Services\Tasks\CountedTasks;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\TaskListSummaries;
use App\Services\Tasks\Tasks;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListPosting;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * What a task list that posts each item knows it told a destination (docs/design.md QUE-4, SEC-28): an item is
 * skipped only for its own post or its own record of being counted, never by its time or through
 * another item. An item whose fact began before a "more items" line or before its destination was set is
 * posted when it reaches the task list; the items a line counted stay counted when another of them leaves;
 * a task list set to post nothing posts nothing; a task list that cannot be read stops no other; and two runs
 * never work at once.
 */
final class TasksCountedTest extends TasksTestCase
{
    /** How many tests of the class have started, so each starts a month after the last one's counts. */
    private static int $started = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->addYears(50)->addMonths(self::$started++)->startOfHour()->addMinutes(5));
    }

    public function test_a_count_that_began_before_a_more_items_line_and_reaches_its_number_after_it_is_posted(): void
    {
        $destination = $this->postSecurityEventsTo();
        $events = $this->app->make(SecurityEvents::class);
        $late = '2001:db8:31::'.dechex(random_int(1, 65535));
        foreach (range(0, TaskSettingNames::DEFAULT_POSTS_PER_RUN + 2) as $source) {
            $this->reachNumber('2001:db8:30:'.dechex($source + 1).'::'.dechex(random_int(1, 65535)));
            if ($source === TaskSettingNames::DEFAULT_POSTS_PER_RUN) {
                // Begins after the first item the line will count and before the line is made.
                $this->travel(1)->seconds();
                $events->countRefusal(SecurityEventType::BadCredential, $late);
            }
            $this->travel(1)->seconds();
        }
        $this->runItemsJob();
        $afterLine = $this->textsAt($destination);
        $this->travel(1)->minutes();

        $this->reachNumber($late, 1);
        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertCount(TaskSettingNames::DEFAULT_POSTS_PER_RUN + 1, $afterLine);
        $this->assertSame('Security events: 3 more new tasks are waiting.', $afterLine[TaskSettingNames::DEFAULT_POSTS_PER_RUN]);
        $this->assertSame([...$afterLine, 'Security events: a new task is waiting.'], $this->textsAt($destination), 'The late count is posted once, and nothing the line counted is.');
    }

    public function test_a_count_that_began_before_its_place_was_set_and_reaches_its_number_after_is_posted(): void
    {
        $subject = '2001:db8:32::'.dechex(random_int(1, 65535));
        $this->postAs(TaskListKey::SecurityEvents, TaskListPosting::none());
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $this->travel(1)->minutes();
        $destination = $this->postSecurityEventsTo();
        $this->travel(1)->minutes();

        $this->reachNumber($subject, 1);
        $this->runItemsJob();

        $this->assertSame(['Security events: a new task is waiting.'], $this->textsAt($destination));
    }

    public function test_an_item_waiting_when_its_place_is_set_is_not_posted_and_one_after_is(): void
    {
        $this->reachNumber('2001:db8:33::'.dechex(random_int(1, 65535)));
        $destination = $this->postSecurityEventsTo();
        $this->runItemsJob();
        $before = $this->textsAt($destination);

        $this->reachNumber('2001:db8:33::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame([], $before, 'What was waiting when the destination was set is not the destination\'s news.');
        $this->assertCount(1, $this->textsAt($destination));
    }

    public function test_the_items_a_line_counted_stay_counted_when_the_first_of_them_leaves_the_task_list(): void
    {
        $this->settingsWith([TaskSettingNames::POSTS_PER_RUN => 2]);
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]));
        $this->travel(1)->minutes();
        $minors = [];
        foreach (range(1, 5) as $made) {
            $minors[] = $this->minorWithoutGuardian();
            $this->travel(1)->seconds();
        }
        $this->runItemsJob();
        $burst = $this->textsAt($destination);
        $this->travel(1)->minutes();

        $this->addGuardian($minors[2]);
        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame(['Guardian missing: a new task is waiting.', 'Guardian missing: a new task is waiting.', 'Guardian missing: 3 more new tasks are waiting.'], $burst);
        $this->assertSame($burst, $this->textsAt($destination), 'The first item the line counted left, and the other two are still counted.');
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_waiting_post_and_a_waiting_line_are_each_handed_again_until_taken(): void
    {
        $this->settingsWith([TaskSettingNames::POSTS_PER_RUN => 1]);
        $destination = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->travel(1)->seconds();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->travel(1)->seconds();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->outbox->unavailable[$destination] = 2;

        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame(['Security events: 2 more new tasks are waiting.', 'Security events: a new task is waiting.'], $this->textsAt($destination), 'Each is handed again until taken, within the run\'s number of posts.');
    }

    public function test_a_line_whose_message_was_never_recorded_is_handed_by_the_next_run(): void
    {
        $destination = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:39::'.dechex(random_int(1, 65535)));
        $taskLists = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $taskList = $taskLists->of($declaration);
        $counted = $this->app->make(CountedTasks::class);
        $sharedPlace = $taskList->posting->destinations[0];
        $told = $counted->at(TaskListKey::SecurityEvents, $sharedPlace);
        $new = array_values(array_filter(
            array_map(static fn (TaskDetails $detail): string => CountedTasks::itemOrigin(TaskListKey::SecurityEvents, $detail), $this->app->make(Tasks::class)->getDetails($taskList)),
            static fn (string $origin): bool => ! array_key_exists($origin, $told),
        ));
        $this->assertCount(1, $new);
        // A run that died after it recorded what its line counted and before the line was handed over.
        $counted->record(TaskListKey::SecurityEvents, $sharedPlace, $new, 'tasksMore.'.$new[0]);

        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertSame(['Security events: 1 more new tasks are waiting.'], $this->textsAt($destination));
    }

    public function test_a_task_list_set_to_post_nothing_with_no_places_posts_nothing_to_the_alert_place(): void
    {
        $alertDestination = $this->alertDestination();
        $taskLists = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $taskLists->change($taskLists->of($declaration), null, TaskListPosting::none())));

        $this->reachNumber('2001:db8:35::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame([], $this->textsAt($alertDestination));
        $this->assertSame([], $taskLists->eachItemDestinations($taskLists->of($declaration)));
    }

    public function test_a_task_list_set_to_the_alert_place_posts_each_item_there(): void
    {
        $alertDestination = $this->alertDestination();
        $taskLists = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $taskLists->change($taskLists->of($declaration), null, new TaskListPosting(PostingMode::AlertDestination, []))));
        $this->travel(1)->minutes();

        $this->reachNumber('2001:db8:36::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame(['Security events: a new task is waiting.'], $this->textsAt($alertDestination));
    }

    public function test_a_task_list_that_cannot_be_read_is_logged_and_the_task_lists_after_it_still_post(): void
    {
        $transport = $this->transport();
        $broken = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $broken)]));
        $destination = 'placeholderSecurity'.$this->ids->next()->value;
        $taskLists = $this->app->make(TaskListSettings::class);
        $real = $this->app->make(TaskListDeclarations::class);
        $security = $real->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($security);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $taskLists->change($taskLists->of($security), null, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]))));
        $declarations = new TaskListDeclarations;
        $declarations->declare(new TaskListDeclaration(TaskListKey::GuardianMissing, 'Guardian missing', [], static fn (): TaskListReader => new class implements TaskListReader
        {
            /**
             * It cannot be read.
             *
             * @return list<TaskDetails>
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function list(): array
            {
                throw new \RuntimeException('The reader cannot be read.');
            }

            /**
             * It cannot be read.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function count(): int
            {
                throw new \RuntimeException('The reader cannot be read.');
            }

            /**
             * It cannot be read.
             *
             * @param  PublicId  $recordId  The record.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function find(PublicId $recordId): ?TaskDetails
            {
                throw new \RuntimeException('The reader cannot be read.');
            }
        }));
        $declarations->declare($security);
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->swap(TaskListDeclarations::class, $declarations);
        $this->app->forgetInstance(TaskListSettings::class);
        $this->app->forgetInstance(TaskListSummaries::class);
        $this->travel(1)->minutes();

        $this->reachNumber('2001:db8:37::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame(['Security events: a new task is waiting.'], $this->textsAt($destination));
        $this->assertTrue($log->has('error', 'A task list\'s new tasks could not be posted; the other lists are posted'));
        $this->swap(TaskListDeclarations::class, $real);
        $this->app->forgetInstance(TaskListSettings::class);
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_run_that_finds_another_at_work_posts_nothing_and_the_next_one_posts(): void
    {
        $destination = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:38::'.dechex(random_int(1, 65535)));
        $holder = $this->otherConnection();
        $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [TaskListSummaries::NEW_ITEMS_LOCK]);
        $summaryHeld = null;
        try {
            $this->runItemsJob();
            $whileHeld = $this->textsAt($destination);
            $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [TaskListSummaries::SUMMARIES_LOCK]);
            $summaryHeld = $this->app->make(TaskListSummaries::class)->post();
        } finally {
            $holder->select('SELECT pg_advisory_unlock_all()');
            DB::purge('taskListLockHolder');
        }
        $this->runItemsJob();

        $this->assertSame([], $whileHeld, 'Another run is at work.');
        $this->assertSame(0, $summaryHeld);
        $this->assertSame(['Security events: a new task is waiting.'], $this->textsAt($destination), 'The claim is free once its holder lets go.');
    }

    /**
     * Set the security events task list to post each item to a new place of this test's own, and every other
     * task list to post nothing.
     *
     * @return string The destination.
     */
    private function postSecurityEventsTo(): string
    {
        $transport = $this->transport();
        $destination = 'placeholderSecurity'.$this->ids->next()->value;
        $this->postAs(TaskListKey::SecurityEvents, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]));

        return $destination;
    }

    /**
     * Name an alert place of this test's own in the settings.
     *
     * @return string The destination.
     */
    private function alertDestination(): string
    {
        $alerts = $this->transport();
        $alertDestination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settingsWith([SystemSettings::ALERT_TRANSPORT => $alerts->id->value, SystemSettings::ALERT_DESTINATION => $alertDestination]);

        return $alertDestination;
    }

    /**
     * Read the settings as their defaults with some values changed.
     *
     * @param  array<string, mixed>  $changed  The values that differ.
     */
    private function settingsWith(array $changed): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $setting) {
            $values[$name] = $setting->default;
        }
        $this->swap(SettingsReader::class, new StaticSettings([...$values, ...$changed]));
        $this->app->forgetInstance(SecurityAlerts::class);
        $this->app->forgetInstance(TaskListSettings::class);
        $this->app->forgetInstance(TaskListSummaries::class);
    }

    /**
     * Count bad credentials of one subject up to the number that makes them an item.
     *
     * @param  string  $subject  The subject.
     * @param  int  $already  How many were counted before.
     */
    private function reachNumber(string $subject, int $already = 0): void
    {
        $events = $this->app->make(SecurityEvents::class);
        for ($count = $already; $count < RateLimitSettings::defaultAlertAt(SecurityEventType::BadCredential); $count++) {
            $events->countRefusal(SecurityEventType::BadCredential, $subject);
        }
    }

    /**
     * The texts a destination was posted, in order.
     *
     * @param  string  $destination  The destination.
     * @return list<string>
     */
    private function textsAt(string $destination): array
    {
        return array_map(static fn (object $message): string => (string) $message->text, $this->outbox->to($destination));
    }

    /**
     * Set one task list to post as given, and every other task list to post nothing.
     *
     * @param  TaskListKey  $posting  The task list that posts.
     * @param  TaskListPosting  $how  How it posts.
     */
    private function postAs(TaskListKey $posting, TaskListPosting $how): void
    {
        $settings = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $taskList = $declaration->key;
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $taskList === $posting ? $how : TaskListPosting::none())));
        }
    }

    /**
     * A second connection to the run's database, which holds a lock as another process would.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.taskListLockHolder' => [...DB::connection()->getConfig(), 'name' => 'taskListLockHolder']]);

        return DB::connection('taskListLockHolder');
    }

    /**
     * Run the job that posts new items as a tick does, with nobody acting.
     */
    private function runItemsJob(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostNewTasks::key()));
        $this->assertCount(1, $events);
        $actors = $this->app->make(ActorContext::class);
        $actors->forget();
        try {
            $events[0]->run($this->app);
        } finally {
            $actors->actAs(FakeActorContext::person());
        }
    }
}
