<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListSummary;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\PostingMode;
use App\Jobs\Tasks\PostNewTasks;
use App\Jobs\Tasks\PostTaskListSummaries;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\TaskListSummaries;
use App\Services\Tasks\Tasks;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListPosting;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\StaticSettings;

/**
 * A task list's daily summary: the scheduled job posts each task list set to a daily summary to its admin channels,
 * saying its name and its count and nothing about a person, once a day however often it runs (QUE-4, SLK-6, SLK-9).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class TaskListSummariesTest extends TasksTestCase
{
    public function test_the_summary_posts_once_a_day_however_often_the_job_runs(): void
    {
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $quiet = 'otherPlaceholderChannel'.$this->ids->next()->value;
        $settings = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $taskList = $declaration->key;
            $posting = match ($taskList) {
                TaskListKey::GuardianMissing => new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $destination)]),
                TaskListKey::Unreachable => new TaskListPosting(PostingMode::None, [new TransportDestination($transport->id, $quiet)]),
                default => TaskListPosting::none(),
            };
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
        $minor = $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));

        $this->runJob();
        $this->runJob();
        $this->travel(1)->days();
        $this->runJob();

        $posts = $this->outbox->to($destination);
        $this->assertCount(2, $posts, 'Once on each of two days.');
        $text = $posts[0]->text;
        $this->assertMatchesRegularExpression('/^Guardian missing: \\d+ waiting\\.$/', $text);
        $this->assertStringNotContainsString($minor->display_name, $text, 'Nothing personal is posted.');
        $this->assertSame([], $this->outbox->to($quiet), 'A task list set to post nothing posts nothing.');
    }

    public function test_a_task_list_that_names_no_summary_of_its_own_posts_its_plain_line_beside_one_that_does(): void
    {
        $transport = $this->transport();
        $plain = 'placeholderChannel'.$this->ids->next()->value;
        $own = 'otherPlaceholderChannel'.$this->ids->next()->value;
        $settings = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $posting = match ($declaration->key) {
                TaskListKey::GuardianMissing => new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $plain)]),
                TaskListKey::PaymentsToRecover => new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $own)]),
                default => TaskListPosting::none(),
            };
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
        $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));

        $this->runJob();

        $this->assertNotNull($this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsToRecover)?->summary());
        $posts = $this->outbox->to($plain);
        $this->assertCount(1, $posts);
        $this->assertMatchesRegularExpression('/^Guardian missing: \\d+ waiting\\.$/', $posts[0]->text, 'Posted as before.');
        foreach ($this->outbox->to($own) as $post) {
            $this->assertStringNotContainsString('waiting.', $post->text, 'A task list with its own summary posts no plain line.');
        }
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_task_list_s_own_summary_is_posted_with_its_values_and_the_link_and_nothing_on_a_day_it_has_nothing_to_say(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        // Every amount is in the organization's one currency, the run's, as the lines other tests leave are.
        $values[SystemSettings::ORGANIZATION_CURRENCY] = self::RUN_CURRENCY;
        $this->swap(SettingsReader::class, new StaticSettings($values));
        $this->app->make(MarkedFrontends::class)->onFile('https://frontend.example.org');
        $said = new class implements TaskListSummary
        {
            /** @var ?array<string, string> What it says; null for nothing. */
            public ?array $values = null;

            /**
             * A notice of the catalogue to a destination, whose wording names `taskListName`, `count` and `link`.
             */
            #[\Override]
            public function notificationKey(): string
            {
                return TaskListSummaries::NOTIFICATION_KEY;
            }

            /**
             * What it is set to say.
             *
             * @param  string  $day  The day.
             * @return ?array<string, string>
             */
            #[\Override]
            public function getValues(string $day): ?array
            {
                return $this->values;
            }
        };
        $real = $this->app->make(TaskListDeclarations::class);
        $declarations = new TaskListDeclarations;
        foreach ($real->all() as $declaration) {
            $declarations->declare($declaration->key === TaskListKey::GuardianMissing
                ? new TaskListDeclaration($declaration->key, $declaration->name, $declaration->startingRoles, $declaration->reader, static fn (): TaskListSummary => $said)
                : $declaration);
        }
        $this->swap(TaskListDeclarations::class, $declarations);
        foreach ([TaskListSettings::class, Tasks::class, TaskListSummaries::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $destination)]));
        $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));

        $this->runJob();
        $nothing = $this->outbox->to($destination);
        $said->values = ['taskListName' => 'Own words', 'count' => '7'];
        $this->travel(1)->hours();
        $this->runJob();

        $this->assertSame([], $nothing, 'Nothing is posted on a day its summary has nothing to say, whatever the task list holds.');
        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertSame('Own words: 7 waiting. https://frontend.example.org/admin/task-lists/guardianMissing', $posts[0]->text);
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
        $this->swap(TaskListDeclarations::class, $real);
    }

    public function test_a_place_that_cannot_take_the_summary_now_is_posted_by_a_later_run_that_day_and_stops_no_other(): void
    {
        $transport = $this->transport();
        $waiting = 'placeholderChannel'.$this->ids->next()->value;
        $taking = 'otherPlaceholderChannel'.$this->ids->next()->value;
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $waiting), new TransportDestination($transport->id, $taking)]));
        $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));
        $this->outbox->unavailable[$waiting] = 1;

        $this->runJob();
        $afterFirst = [count($this->outbox->to($waiting)), count($this->outbox->to($taking))];
        $this->travel(1)->hours();
        $this->runJob();

        $this->assertSame([0, 1], $afterFirst, 'The destination that could not take it waits, and the other is posted.');
        $this->assertCount(1, $this->outbox->to($waiting), 'A later run that day hands the waiting summary over.');
        $this->assertCount(1, $this->outbox->to($taking));
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostTaskListSummaries::key()));
        $this->assertSame('0 * * * *', $events[0]->expression ?? null);
    }

    public function test_a_place_that_cannot_take_a_new_items_post_now_is_posted_by_the_next_run_and_stops_no_other(): void
    {
        $transport = $this->transport();
        $waiting = 'placeholderChannel'.$this->ids->next()->value;
        $taking = 'otherPlaceholderChannel'.$this->ids->next()->value;
        // Far enough ahead that every young person other tests left behind is grown, and not as far as
        // the other test of new items, whose young people this leaves grown by then.
        $this->travelTo(CarbonImmutable::now()->addYears(10)->startOfMinute());
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $waiting), new TransportDestination($transport->id, $taking)]));
        $this->travel(1)->minutes();
        $this->minorWithoutGuardian();
        $this->outbox->unavailable[$waiting] = 1;

        $this->runItemsJob();
        $afterFirst = [count($this->outbox->to($waiting)), count($this->outbox->to($taking))];
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame([0, 1], $afterFirst);
        $this->assertCount(1, $this->outbox->to($waiting));
        $this->assertCount(1, $this->outbox->to($taking));
        // Put back what this changed: a task list's posting moment is when its mode was last set.
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_summary_a_place_cannot_take_for_two_hourly_runs_is_posted_once_when_it_can_and_never_given_up_by_age(): void
    {
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $destination)]));
        $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(9));
        $this->outbox->unavailable[$destination] = 2;

        $this->runJob();
        $this->travel(1)->hours();
        $this->runJob();
        $this->travel(1)->hours();
        $this->runJob();
        $this->travel(1)->hours();
        $this->runJob();

        $this->assertCount(1, $this->outbox->to($destination), 'Posted once, by the first run the destination could take it in.');
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    #[Group('slow')]
    public function test_a_new_items_post_a_place_cannot_take_for_forty_runs_of_the_minute_job_is_posted_once_when_it_can(): void
    {
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $this->travelTo(CarbonImmutable::now()->addYears(15)->startOfMinute());
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]));
        $this->travel(1)->minutes();
        $this->minorWithoutGuardian();
        $this->outbox->unavailable[$destination] = 40;

        foreach (range(1, 42) as $run) {
            $this->runItemsJob();
            $this->travel(1)->minutes();
        }

        $this->assertCount(1, $this->outbox->to($destination), 'Posted once, past the task list\'s whole backoff, by the run the destination could take it in.');
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_task_list_set_to_post_each_item_posts_each_new_item_once_and_nothing_personal(): void
    {
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        // Far enough ahead that every young person other tests left behind is grown and older than the setting.
        $this->travelTo(CarbonImmutable::now()->addYears(20)->startOfMinute());
        $before = $this->minorWithoutGuardian();
        $this->travel(1)->minutes();
        $settings = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $taskList = $declaration->key;
            $posting = $taskList === TaskListKey::GuardianMissing ? new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]) : TaskListPosting::none();
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
        $this->travel(1)->minutes();
        $first = $this->minorWithoutGuardian();
        $second = $this->minorWithoutGuardian();

        $this->runItemsJob();
        $this->runItemsJob();

        $posts = $this->outbox->to($destination);
        $this->assertCount(2, $posts, 'One post for each of the two items that came since, however often the job runs; none for the one before.');
        foreach ($posts as $post) {
            $this->assertSame('Guardian missing: a new task is waiting.', $post->text);
            foreach ([$before, $first, $second] as $minor) {
                $this->assertStringNotContainsString($minor->display_name, $post->text);
            }
        }
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostNewTasks::key()));
        $this->assertSame('* * * * *', $events[0]->expression ?? null);
        $this->assertContains(PostNewTasks::class, $this->app->make(SchedulableJobs::class)->all());
    }

    public function test_a_young_person_recorded_before_the_task_list_posts_each_item_is_posted_once_on_becoming_a_member(): void
    {
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        // Further ahead than the other tests of new items, whose young people are grown by then.
        $this->travelTo(CarbonImmutable::now()->addYears(30)->startOfMinute());
        $minor = $this->people->person(12);
        $this->travel(1)->minutes();
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]));
        $this->travel(1)->minutes();
        $this->runItemsJob();
        $beforeJoining = count($this->outbox->to($destination));
        $this->travel(1)->minutes();

        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $minor);
        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame(0, $beforeJoining, 'A young person who is no member is no item.');
        $this->assertCount(1, $this->outbox->to($destination), 'The item came when they became a member, after the task list was set to post: one post.');
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_burst_of_new_items_past_what_one_run_posts_is_that_many_posts_and_one_line_and_nothing_twice(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        // Every amount is in the organization's one currency, the run's, as the lines other tests leave are.
        $values[SystemSettings::ORGANIZATION_CURRENCY] = self::RUN_CURRENCY;
        $this->swap(SettingsReader::class, new StaticSettings([...$values, TaskSettingNames::POSTS_PER_RUN => 2]));
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        // Further ahead than the other tests of new items, whose young people are grown by then.
        $this->travelTo(CarbonImmutable::now()->addYears(40)->startOfMinute());
        $this->postAs(TaskListKey::GuardianMissing, new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $destination)]));
        $this->travel(1)->minutes();
        foreach (range(1, 5) as $made) {
            $this->minorWithoutGuardian();
        }

        $this->runItemsJob();
        $burst = array_map(static fn (object $post): string => (string) $post->text, $this->outbox->to($destination));
        $this->travel(1)->minutes();
        $this->runItemsJob();
        $again = count($this->outbox->to($destination));
        $this->travel(1)->minutes();
        $this->minorWithoutGuardian();
        $this->runItemsJob();

        $this->assertSame([
            'Guardian missing: a new task is waiting.',
            'Guardian missing: a new task is waiting.',
            'Guardian missing: 3 more new tasks are waiting.',
        ], $burst, 'The run\'s number of posts, then one line for the rest.');
        $this->assertSame(3, $again, 'The next run posts nothing twice, and not the items the line counted.');
        $this->assertCount(4, $this->outbox->to($destination), 'An item that comes later is posted.');
        $this->assertSame('Guardian missing: a new task is waiting.', $this->outbox->to($destination)[3]->text);
        $this->postAs(TaskListKey::GuardianMissing, TaskListPosting::none());
    }

    public function test_a_post_links_to_the_task_lists_page_at_the_frontend_once_one_is_registered(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        // Every amount is in the organization's one currency, the run's, as the lines other tests leave are.
        $values[SystemSettings::ORGANIZATION_CURRENCY] = self::RUN_CURRENCY;
        $this->swap(SettingsReader::class, new StaticSettings($values));
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org/');
        $transport = $this->transport();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $taskLists = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $taskList = $declaration->key;
            $posting = $taskList === TaskListKey::GuardianMissing ? new TaskListPosting(PostingMode::DailySummary, [new TransportDestination($transport->id, $destination)]) : TaskListPosting::none();
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $taskLists->change($taskLists->of($declaration), null, $posting)));
        }
        $this->minorWithoutGuardian();

        $this->runJob();

        $this->assertMatchesRegularExpression('#^Guardian missing: \d+ waiting\. https://members\.example\.org/admin/task-lists/guardianMissing$#', $this->outbox->to($destination)[0]->text ?? '');
        $this->app->make(MarkedFrontends::class)->noneOnFile();
        $this->assertSame('', $this->app->make(TaskListSummaries::class)->link(TaskListKey::GuardianMissing), 'No address, no link.');
    }

    public function test_the_job_is_scheduled_hourly_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(PostTaskListSummaries::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->description === PostTaskListSummaries::key(),
        ));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->assertSame(TaskListSummaries::NOTIFICATION_KEY, TaskListSummaries::notification()->key);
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
     * Run the job that posts new items as the scheduler does.
     */
    private function runItemsJob(): void
    {
        $this->runScheduled(PostNewTasks::key());
    }

    /**
     * Run the job as the scheduler does.
     */
    private function runJob(): void
    {
        $this->runScheduled(PostTaskListSummaries::key());
    }

    /**
     * Run a built-in job through the schedule's own event, as a tick does: with nobody acting, as the
     * scheduler's process has nobody.
     *
     * @param  string  $key  The job's name in the schedule.
     */
    private function runScheduled(string $key): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === $key));
        $this->assertCount(1, $events);
        $actors = $this->app->make(ActorContext::class);
        $actors->forget();
        try {
            $events[0]->run($this->app);
        } finally {
            $this->assertNull($actors->current(), 'The job puts back nobody acting when it ends.');
            $actors->actAs(FakeActorContext::person());
        }
    }
}
