<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\PostingMode;
use App\Jobs\Tasks\PostNewTasks;
use App\Services\Tasks\TaskListSettings;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListPosting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Feature\Tasks\TasksTestCase;
use Tests\Support\FakeActorContext;

/**
 * A task list's post that its destination refuses is no new item of the system faults task list (docs/design.md LOG-5,
 * QUE-4): with that task list posting each item to a destination that refuses every post, the line that says a
 * post failed never becomes an item to post, so a refusing destination is never sent the failure of its own
 * last refusal, run after run.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class TaskListPostRefusedTest extends TasksTestCase
{
    #[Group('slow')]
    public function test_a_refused_post_of_a_system_fault_is_no_new_item_of_the_same_task_list(): void
    {
        $destination = 'placeholderFaults'.$this->ids->next()->value;
        $settings = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SystemFaults);
        $this->assertNotNull($declaration);
        $posting = new TaskListPosting(PostingMode::EachItem, [new TransportDestination($this->transport()->id, $destination)]);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        $this->outbox->refused = [$destination];
        $this->travel(1)->minutes();
        $before = (int) DB::table('log_entries')->max('id');
        $this->swap(LoggerInterface::class, $this->app->make('log'));
        $this->app->make(LoggerInterface::class)->error('A sample fault of the run '.$this->ids->next()->value);

        foreach (range(1, 5) as $run) {
            $this->runItemsJob();
            $this->travel(1)->minutes();
        }

        // Items other tests of the run left are posted and refused too, a run's number at a time.
        $failed = $this->failedPosts($before);
        $this->assertNotSame([], $failed, 'The faults were posted, and refused.');
        $items = array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, (array) $declaration->reader()->list());
        $this->assertSame([], array_values(array_intersect($failed, $items)), 'The line that says a post failed is no item to post.');
    }

    /**
     * The ids of the lines that say a post to a destination failed, logged since a line.
     *
     * @param  int  $before  The row key of the last line before.
     * @return list<string>
     */
    private function failedPosts(int $before): array
    {
        return array_values(array_map('strval', DB::table('log_entries')->where('level', 'error')->where('id', '>', $before)
            ->where('message', 'A post to a destination failed and is not sent again')->orderBy('id')->pluck('public_id')->all()));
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
