<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\PostingMode;
use App\Jobs\Queues\PostQueueItems;
use App\Services\Queues\QueueSettings;
use App\Support\Notifications\SharedPlace;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueuePosting;
use App\Support\Refusal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Feature\Queues\QueuesTestCase;
use Tests\Support\FakeActorContext;

/**
 * A queue's post that its place refuses is no new item of the system faults queue (docs/design.md LOG-5,
 * QUE-4): with that queue posting each item to a place that refuses every post, the line that says a
 * post failed never becomes an item to post, so a refusing place is never sent the failure of its own
 * last refusal, run after run.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class QueuePostRefusedTest extends QueuesTestCase
{
    #[Group('slow')]
    public function test_a_refused_post_of_a_system_fault_is_no_new_item_of_the_same_queue(): void
    {
        $place = 'placeholderFaults'.$this->ids->next()->value;
        $settings = $this->app->make(QueueSettings::class);
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SystemFaults);
        $this->assertNotNull($declaration);
        $posting = new QueuePosting(PostingMode::EachItem, [new SharedPlace($this->transport()->id, $place)]);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        $this->outbox->refused = [$place];
        $this->travel(1)->minutes();
        $before = (int) DB::table('log_entries')->max('id');
        $this->app->instance(LoggerInterface::class, $this->app->make('log'));
        $this->app->make(LoggerInterface::class)->error('A sample fault of the run '.$this->ids->next()->value);

        foreach (range(1, 5) as $run) {
            $this->runItemsJob();
            $this->travel(1)->minutes();
        }

        // Items other tests of the run left are posted and refused too, a run's number at a time.
        $failed = $this->failedPosts($before);
        $this->assertNotSame([], $failed, 'The faults were posted, and refused.');
        $items = array_map(static fn (QueueFact $fact): string => $fact->recordId->value, (array) $declaration->reader()->items());
        $this->assertSame([], array_values(array_intersect($failed, $items)), 'The line that says a post failed is no item to post.');
    }

    /**
     * The ids of the lines that say a post to a shared place failed, logged since a line.
     *
     * @param  int  $before  The row key of the last line before.
     * @return list<string>
     */
    private function failedPosts(int $before): array
    {
        return array_values(array_map('strval', DB::table('log_entries')->where('level', 'error')->where('id', '>', $before)
            ->where('message', 'A post to a shared place failed and is not sent again')->orderBy('id')->pluck('public_id')->all()));
    }

    /**
     * Run the job that posts new items as a tick does, with nobody acting.
     */
    private function runItemsJob(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostQueueItems::key()));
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
