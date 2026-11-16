<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\ActorContext;
use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\PostingMode;
use App\Enums\RateLimits\SecurityEventType;
use App\Jobs\Queues\PostQueueItems;
use App\Services\Queues\CountedQueueItems;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueSettings;
use App\Services\Queues\QueueSummaries;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueuePosting;
use App\Support\Queues\QueueSettingNames;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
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
 * What a queue that posts each item knows it told a place (docs/design.md QUE-4, SEC-28): an item is
 * skipped only for its own post or its own record of being counted, never by its time or through
 * another item. An item whose fact began before a "more items" line or before its place was set is
 * posted when it reaches the queue; the items a line counted stay counted when another of them leaves;
 * a queue set to post nothing posts nothing; a queue that cannot be read stops no other; and two runs
 * never work at once.
 */
final class QueueItemsCountedTest extends QueuesTestCase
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
        $place = $this->postSecurityEventsTo();
        $events = $this->app->make(SecurityEvents::class);
        $late = '2001:db8:31::'.dechex(random_int(1, 65535));
        foreach (range(0, QueueSettingNames::DEFAULT_POSTS_PER_RUN + 2) as $source) {
            $this->reachNumber('2001:db8:30:'.dechex($source + 1).'::'.dechex(random_int(1, 65535)));
            if ($source === QueueSettingNames::DEFAULT_POSTS_PER_RUN) {
                // Begins after the first item the line will count and before the line is made.
                $this->travel(1)->seconds();
                $events->countRefusal(SecurityEventType::BadCredential, $late);
            }
            $this->travel(1)->seconds();
        }
        $this->runItemsJob();
        $afterLine = $this->textsAt($place);
        $this->travel(1)->minutes();

        $this->reachNumber($late, 1);
        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertCount(QueueSettingNames::DEFAULT_POSTS_PER_RUN + 1, $afterLine);
        $this->assertSame('Security events: 3 more new items are waiting.', $afterLine[QueueSettingNames::DEFAULT_POSTS_PER_RUN]);
        $this->assertSame([...$afterLine, 'Security events: a new item is waiting.'], $this->textsAt($place), 'The late count is posted once, and nothing the line counted is.');
    }

    public function test_a_count_that_began_before_its_place_was_set_and_reaches_its_number_after_is_posted(): void
    {
        $subject = '2001:db8:32::'.dechex(random_int(1, 65535));
        $this->postAs(QueueKey::SecurityEvents, QueuePosting::none());
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $this->travel(1)->minutes();
        $place = $this->postSecurityEventsTo();
        $this->travel(1)->minutes();

        $this->reachNumber($subject, 1);
        $this->runItemsJob();

        $this->assertSame(['Security events: a new item is waiting.'], $this->textsAt($place));
    }

    public function test_an_item_waiting_when_its_place_is_set_is_not_posted_and_one_after_is(): void
    {
        $this->reachNumber('2001:db8:33::'.dechex(random_int(1, 65535)));
        $place = $this->postSecurityEventsTo();
        $this->runItemsJob();
        $before = $this->textsAt($place);

        $this->reachNumber('2001:db8:33::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame([], $before, 'What was waiting when the place was set is not the place\'s news.');
        $this->assertCount(1, $this->textsAt($place));
    }

    public function test_the_items_a_line_counted_stay_counted_when_the_first_of_them_leaves_the_queue(): void
    {
        $this->settingsWith([QueueSettingNames::POSTS_PER_RUN => 2]);
        $transport = $this->transport();
        $place = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(QueueKey::GuardianMissing, new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $place)]));
        $this->travel(1)->minutes();
        $minors = [];
        foreach (range(1, 5) as $made) {
            $minors[] = $this->minorWithoutGuardian();
            $this->travel(1)->seconds();
        }
        $this->runItemsJob();
        $burst = $this->textsAt($place);
        $this->travel(1)->minutes();

        $this->addGuardian($minors[2]);
        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame(['Guardian missing: a new item is waiting.', 'Guardian missing: a new item is waiting.', 'Guardian missing: 3 more new items are waiting.'], $burst);
        $this->assertSame($burst, $this->textsAt($place), 'The first item the line counted left, and the other two are still counted.');
        $this->postAs(QueueKey::GuardianMissing, QueuePosting::none());
    }

    public function test_a_waiting_post_and_a_waiting_line_are_each_handed_again_until_taken(): void
    {
        $this->settingsWith([QueueSettingNames::POSTS_PER_RUN => 1]);
        $place = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->travel(1)->seconds();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->travel(1)->seconds();
        $this->reachNumber('2001:db8:34::'.dechex(random_int(1, 65535)));
        $this->outbox->unavailable[$place] = 2;

        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();
        $this->travel(1)->minutes();
        $this->runItemsJob();

        $this->assertSame(['Security events: 2 more new items are waiting.', 'Security events: a new item is waiting.'], $this->textsAt($place), 'Each is handed again until taken, within the run\'s number of posts.');
    }

    public function test_a_line_whose_message_was_never_recorded_is_handed_by_the_next_run(): void
    {
        $place = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:39::'.dechex(random_int(1, 65535)));
        $queues = $this->app->make(QueueSettings::class);
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $queue = $queues->of($declaration);
        $counted = $this->app->make(CountedQueueItems::class);
        $sharedPlace = $queue->posting->places[0];
        $told = $counted->at(QueueKey::SecurityEvents, $sharedPlace);
        $new = array_values(array_filter(
            array_map(static fn (QueueFact $fact): string => CountedQueueItems::itemOrigin(QueueKey::SecurityEvents, $fact), $this->app->make(QueueItems::class)->facts($queue)),
            static fn (string $origin): bool => ! array_key_exists($origin, $told),
        ));
        $this->assertCount(1, $new);
        // A run that died after it recorded what its line counted and before the line was handed over.
        $counted->record(QueueKey::SecurityEvents, $sharedPlace, $new, 'queueItemsMore.'.$new[0]);

        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertSame(['Security events: 1 more new items are waiting.'], $this->textsAt($place));
    }

    public function test_a_queue_set_to_post_nothing_with_no_places_posts_nothing_to_the_alert_place(): void
    {
        $alertPlace = $this->alertPlace();
        $queues = $this->app->make(QueueSettings::class);
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $queues->change($queues->of($declaration), null, QueuePosting::none())));

        $this->reachNumber('2001:db8:35::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame([], $this->textsAt($alertPlace));
        $this->assertSame([], $queues->eachItemPlaces($queues->of($declaration)));
    }

    public function test_a_queue_set_to_the_alert_place_posts_each_item_there(): void
    {
        $alertPlace = $this->alertPlace();
        $queues = $this->app->make(QueueSettings::class);
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $queues->change($queues->of($declaration), null, new QueuePosting(PostingMode::AlertPlace, []))));
        $this->travel(1)->minutes();

        $this->reachNumber('2001:db8:36::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame(['Security events: a new item is waiting.'], $this->textsAt($alertPlace));
    }

    public function test_a_queue_that_cannot_be_read_is_logged_and_the_queues_after_it_still_post(): void
    {
        $transport = $this->transport();
        $broken = 'placeholderChannel'.$this->ids->next()->value;
        $this->postAs(QueueKey::GuardianMissing, new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $broken)]));
        $place = 'placeholderSecurity'.$this->ids->next()->value;
        $queues = $this->app->make(QueueSettings::class);
        $real = $this->app->make(QueueDeclarations::class);
        $security = $real->find(QueueKey::SecurityEvents);
        $this->assertNotNull($security);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $queues->change($queues->of($security), null, new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $place)]))));
        $declarations = new QueueDeclarations;
        $declarations->declare(new QueueDeclaration(QueueKey::GuardianMissing, 'Guardian missing', [], static fn (): QueueReader => new class implements QueueReader
        {
            /**
             * It cannot be read.
             *
             * @return list<QueueFact>
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function items(): array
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
            public function find(PublicId $recordId): ?QueueFact
            {
                throw new \RuntimeException('The reader cannot be read.');
            }
        }));
        $declarations->declare($security);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->instance(QueueDeclarations::class, $declarations);
        $this->app->forgetInstance(QueueSettings::class);
        $this->app->forgetInstance(QueueSummaries::class);
        $this->travel(1)->minutes();

        $this->reachNumber('2001:db8:37::'.dechex(random_int(1, 65535)));
        $this->runItemsJob();

        $this->assertSame(['Security events: a new item is waiting.'], $this->textsAt($place));
        $this->assertTrue($log->has('error', 'A queue\'s new items could not be posted; the other queues are posted'));
        $this->app->instance(QueueDeclarations::class, $real);
        $this->app->forgetInstance(QueueSettings::class);
        $this->postAs(QueueKey::GuardianMissing, QueuePosting::none());
    }

    public function test_a_run_that_finds_another_at_work_posts_nothing_and_the_next_one_posts(): void
    {
        $place = $this->postSecurityEventsTo();
        $this->reachNumber('2001:db8:38::'.dechex(random_int(1, 65535)));
        $holder = $this->otherConnection();
        $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [QueueSummaries::NEW_ITEMS_LOCK]);
        $summaryHeld = null;
        try {
            $this->runItemsJob();
            $whileHeld = $this->textsAt($place);
            $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [QueueSummaries::SUMMARIES_LOCK]);
            $summaryHeld = $this->app->make(QueueSummaries::class)->post();
        } finally {
            $holder->select('SELECT pg_advisory_unlock_all()');
            DB::purge('queueLockHolder');
        }
        $this->runItemsJob();

        $this->assertSame([], $whileHeld, 'Another run is at work.');
        $this->assertSame(0, $summaryHeld);
        $this->assertSame(['Security events: a new item is waiting.'], $this->textsAt($place), 'The claim is free once its holder lets go.');
    }

    /**
     * Set the security events queue to post each item to a new place of this test's own, and every other
     * queue to post nothing.
     *
     * @return string The place.
     */
    private function postSecurityEventsTo(): string
    {
        $transport = $this->transport();
        $place = 'placeholderSecurity'.$this->ids->next()->value;
        $this->postAs(QueueKey::SecurityEvents, new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $place)]));

        return $place;
    }

    /**
     * Name an alert place of this test's own in the settings.
     *
     * @return string The place.
     */
    private function alertPlace(): string
    {
        $alerts = $this->transport();
        $alertPlace = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settingsWith([SystemSettings::ALERT_TRANSPORT => $alerts->id->value, SystemSettings::ALERT_PLACE => $alertPlace]);

        return $alertPlace;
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
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, ...$changed]));
        $this->app->forgetInstance(SecurityAlerts::class);
        $this->app->forgetInstance(QueueSettings::class);
        $this->app->forgetInstance(QueueSummaries::class);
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
     * The texts a place was posted, in order.
     *
     * @param  string  $place  The place.
     * @return list<string>
     */
    private function textsAt(string $place): array
    {
        return array_map(static fn (object $message): string => (string) $message->text, $this->outbox->to($place));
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
        foreach ($this->app->make(QueueDeclarations::class)->all() as $declaration) {
            $queue = $declaration->key;
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $queue === $posting ? $how : QueuePosting::none())));
        }
    }

    /**
     * A second connection to the run's database, which holds a lock as another process would.
     */
    private function otherConnection(): Connection
    {
        config(['database.connections.queueLockHolder' => [...DB::connection()->getConfig(), 'name' => 'queueLockHolder']]);

        return DB::connection('queueLockHolder');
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
