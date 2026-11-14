<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\PostingMode;
use App\Jobs\Queues\PostQueueItems;
use App\Jobs\Queues\PostQueueSummaries;
use App\Services\Queues\QueueSettings;
use App\Services\Queues\QueueSummaries;
use App\Support\Notifications\SharedPlace;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueuePosting;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A queue's daily summary (docs/design.md QUE-4, SLK-6, SLK-9): the scheduled job posts each queue set to
 * a daily summary to its admin channels, through the notifications part and the message transport the
 * provider registry gives. It says the queue's name and its count and nothing about a person, posts once
 * a day however often it runs, and posts nothing for a queue set to post nothing.
 */
final class QueueSummariesTest extends QueuesTestCase
{
    public function test_the_summary_posts_once_a_day_however_often_the_job_runs(): void
    {
        $transport = $this->transport();
        $place = 'placeholderChannel'.$this->ids->next()->value;
        $quiet = 'otherPlaceholderChannel'.$this->ids->next()->value;
        $settings = $this->app->make(QueueSettings::class);
        $declarations = $this->app->make(QueueDeclarations::class);
        foreach (QueueKey::cases() as $queue) {
            $declaration = $declarations->find($queue);
            $this->assertNotNull($declaration);
            $posting = match ($queue) {
                QueueKey::GuardianMissing => new QueuePosting(PostingMode::DailySummary, [new SharedPlace($transport->id, $place)]),
                QueueKey::Unreachable => new QueuePosting(PostingMode::None, [new SharedPlace($transport->id, $quiet)]),
                default => QueuePosting::none(),
            };
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
        $minor = $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));

        $this->runJob();
        $this->runJob();
        $this->travel(1)->days();
        $this->runJob();

        $posts = $this->outbox->to($place);
        $this->assertCount(2, $posts, 'Once on each of two days.');
        $text = $posts[0]->text;
        $this->assertMatchesRegularExpression('/^Guardian missing: \\d+ waiting\\.$/', $text);
        $this->assertStringNotContainsString($minor->name, $text, 'Nothing personal is posted.');
        $this->assertSame([], $this->outbox->to($quiet), 'A queue set to post nothing posts nothing.');
    }

    public function test_a_place_that_cannot_take_the_summary_now_is_posted_by_a_later_run_that_day_and_stops_no_other(): void
    {
        $transport = $this->transport();
        $waiting = 'placeholderChannel'.$this->ids->next()->value;
        $taking = 'otherPlaceholderChannel'.$this->ids->next()->value;
        $this->postAs(QueueKey::GuardianMissing, new QueuePosting(PostingMode::DailySummary, [new SharedPlace($transport->id, $waiting), new SharedPlace($transport->id, $taking)]));
        $this->minorWithoutGuardian();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));
        $this->outbox->unavailable[$waiting] = 1;

        $this->runJob();
        $afterFirst = [count($this->outbox->to($waiting)), count($this->outbox->to($taking))];
        $this->travel(1)->hours();
        $this->runJob();

        $this->assertSame([0, 1], $afterFirst, 'The place that could not take it waits, and the other is posted.');
        $this->assertCount(1, $this->outbox->to($waiting), 'A later run that day hands the waiting summary over.');
        $this->assertCount(1, $this->outbox->to($taking));
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostQueueSummaries::key()));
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
        $this->postAs(QueueKey::GuardianMissing, new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $waiting), new SharedPlace($transport->id, $taking)]));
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
        // Put back what this changed: a queue's posting moment is when its mode was last set.
        $this->postAs(QueueKey::GuardianMissing, QueuePosting::none());
    }

    public function test_a_queue_set_to_post_each_item_posts_each_new_item_once_and_nothing_personal(): void
    {
        $transport = $this->transport();
        $place = 'placeholderChannel'.$this->ids->next()->value;
        // Far enough ahead that every young person other tests left behind is grown and older than the setting.
        $this->travelTo(CarbonImmutable::now()->addYears(20)->startOfMinute());
        $before = $this->minorWithoutGuardian();
        $this->travel(1)->minutes();
        $settings = $this->app->make(QueueSettings::class);
        foreach (QueueKey::cases() as $queue) {
            $declaration = $this->app->make(QueueDeclarations::class)->find($queue);
            $this->assertNotNull($declaration);
            $posting = $queue === QueueKey::GuardianMissing ? new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $place)]) : QueuePosting::none();
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
        $this->travel(1)->minutes();
        $first = $this->minorWithoutGuardian();
        $second = $this->minorWithoutGuardian();

        $this->runItemsJob();
        $this->runItemsJob();

        $posts = $this->outbox->to($place);
        $this->assertCount(2, $posts, 'One post for each of the two items that came since, however often the job runs; none for the one before.');
        foreach ($posts as $post) {
            $this->assertSame('Guardian missing: a new item is waiting.', $post->text);
            foreach ([$before, $first, $second] as $minor) {
                $this->assertStringNotContainsString($minor->name, $post->text);
            }
        }
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostQueueItems::key()));
        $this->assertSame('* * * * *', $events[0]->expression ?? null);
        $this->assertContains(PostQueueItems::class, $this->app->make(SchedulableJobs::class)->all());
    }

    public function test_a_post_links_to_the_queues_page_at_the_frontend_once_its_address_is_set(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings([...$values, SystemSettings::FRONTEND_ADDRESS => 'https://members.example.org/']);
        $this->app->instance(SettingsReader::class, $settings);
        $transport = $this->transport();
        $place = 'placeholderChannel'.$this->ids->next()->value;
        $queues = $this->app->make(QueueSettings::class);
        foreach (QueueKey::cases() as $queue) {
            $declaration = $this->app->make(QueueDeclarations::class)->find($queue);
            $this->assertNotNull($declaration);
            $posting = $queue === QueueKey::GuardianMissing ? new QueuePosting(PostingMode::DailySummary, [new SharedPlace($transport->id, $place)]) : QueuePosting::none();
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $queues->change($queues->of($declaration), null, $posting)));
        }
        $this->minorWithoutGuardian();

        $this->runJob();

        $this->assertMatchesRegularExpression('#^Guardian missing: \d+ waiting\. https://members\.example\.org/admin/queues/guardianMissing$#', $this->outbox->to($place)[0]->text ?? '');
        $settings->set(SystemSettings::FRONTEND_ADDRESS, '');
        $this->assertSame('', $this->app->make(QueueSummaries::class)->link(QueueKey::GuardianMissing), 'No address, no link.');
    }

    public function test_the_job_is_scheduled_hourly_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(PostQueueSummaries::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->description === PostQueueSummaries::key(),
        ));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->assertSame(QueueSummaries::NOTIFICATION_KEY, QueueSummaries::notification()->key);
    }

    /**
     * Set one queue to post as given, and every other queue to post nothing.
     *
     * @param  QueueKey  $posting  The queue that posts.
     * @param  QueuePosting  $how  How it posts.
     */
    private function postAs(QueueKey $posting, QueuePosting $how): void
    {
        $settings = $this->app->make(QueueSettings::class);
        foreach (QueueKey::cases() as $queue) {
            $declaration = $this->app->make(QueueDeclarations::class)->find($queue);
            $this->assertNotNull($declaration);
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $queue === $posting ? $how : QueuePosting::none())));
        }
    }

    /**
     * Run the job that posts new items as the scheduler does.
     */
    private function runItemsJob(): void
    {
        $this->runScheduled(PostQueueItems::key());
    }

    /**
     * Run the job as the scheduler does.
     */
    private function runJob(): void
    {
        $this->runScheduled(PostQueueSummaries::key());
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
