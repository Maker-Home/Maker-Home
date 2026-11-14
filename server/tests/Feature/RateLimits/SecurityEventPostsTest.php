<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Queues\PostingMode;
use App\Enums\RateLimits\SecurityEventKind;
use App\Jobs\Queues\PostQueueItems;
use App\Services\Queues\QueueSettings;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Notifications\SharedPlace;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueuePosting;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Queues\QueuesTestCase;
use Tests\Support\FakeActorContext;

/**
 * Security events reach a person as posts (docs/design.md SEC-28, QUE-4): with the security events queue
 * set to post each item, one count past its number is posted once however often the job runs; a key's
 * second new address is posted again; and one source over its limit window after window is posted once,
 * not once a window.
 */
final class SecurityEventPostsTest extends QueuesTestCase
{
    private string $place;

    /** How many tests of the class have started, so each starts a month after the last one's counts. */
    private static int $started = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Far ahead, and a month past the class's last test, so no count another test left is new to the queue's setting.
        $this->travelTo(CarbonImmutable::now()->addYears(30)->addMonths(self::$started++)->startOfHour()->addMinutes(5));
        $transport = $this->transport();
        $this->place = 'placeholderSecurity'.$this->ids->next()->value;
        $settings = $this->app->make(QueueSettings::class);
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $posting = new QueuePosting(PostingMode::EachItem, [new SharedPlace($transport->id, $this->place)]);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        $this->travel(1)->minutes();
    }

    public function test_one_count_past_its_number_is_posted_once_however_often_the_job_runs(): void
    {
        $subject = '2001:db8:26::'.dechex(random_int(1, 65535));
        for ($count = 0; $count < RateLimitSettings::defaultAlertAt(SecurityEventKind::BadCredential); $count++) {
            $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventKind::BadCredential, $subject);
        }

        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertCount(1, $this->outbox->to($this->place));
        $this->assertSame('Security events: a new item is waiting.', $this->outbox->to($this->place)[0]->text);
    }

    public function test_a_keys_second_new_address_is_posted_again(): void
    {
        $keyId = $this->ids->next()->value;
        $events = $this->app->make(SecurityEvents::class);
        $events->countRefusal(SecurityEventKind::KeyNewAddress, $keyId.' 2001:db8:26::a');
        $this->runItemsJob();
        $this->travel(1)->hours();

        $events->countRefusal(SecurityEventKind::KeyNewAddress, $keyId.' 2001:db8:26::b');
        $this->runItemsJob();

        $this->assertCount(2, $this->outbox->to($this->place), 'The second address is posted while the first is still in the queue.');
    }

    public function test_one_source_over_its_limit_for_several_windows_is_posted_once(): void
    {
        $subject = '2001:db8:26::'.dechex(random_int(1, 65535));
        $events = $this->app->make(SecurityEvents::class);
        for ($window = 0; $window < 3; $window++) {
            for ($count = 0; $count < RateLimitSettings::defaultAlertAt(SecurityEventKind::OverLimit); $count++) {
                $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, CarbonImmutable::now()->addSeconds(30));
            }
            $this->runItemsJob();
            $this->travel(1)->minutes();
        }

        $this->assertCount(1, $this->outbox->to($this->place));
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
