<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\Tasks\PostingMode;
use App\Jobs\Tasks\PostNewTasks;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\TaskListSummaries;
use App\Support\Notifications\TransportDestination;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListPosting;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\Tasks\TasksTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * Security events reach a person as posts (docs/design.md SEC-28, QUE-4): with the security events task list
 * set to post each item, one count past its number is posted once however often the job runs; a key's
 * second new address is posted again; and one source over its limit window after window is posted once,
 * not once a window.
 */
final class SecurityEventPostsTest extends TasksTestCase
{
    private string $destination;

    /** How many tests of the class have started, so each starts a month after the last one's counts. */
    private static int $started = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Far ahead, and a month past the class's last test, so no count another test left is new to the task list's setting.
        $this->travelTo(CarbonImmutable::now()->addYears(30)->addMonths(self::$started++)->startOfHour()->addMinutes(5));
        $transport = $this->transport();
        $this->destination = 'placeholderSecurity'.$this->ids->next()->value;
        $settings = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $posting = new TaskListPosting(PostingMode::EachItem, [new TransportDestination($transport->id, $this->destination)]);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        $this->travel(1)->minutes();
    }

    public function test_one_count_past_its_number_is_posted_once_however_often_the_job_runs(): void
    {
        $subject = '2001:db8:26::'.dechex(random_int(1, 65535));
        for ($count = 0; $count < RateLimitSettings::defaultAlertAt(SecurityEventType::BadCredential); $count++) {
            $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        }

        $this->runItemsJob();
        $this->runItemsJob();

        $this->assertCount(1, $this->outbox->to($this->destination));
        $this->assertSame('Security events: a new task is waiting.', $this->outbox->to($this->destination)[0]->text);
    }

    public function test_a_keys_second_new_address_is_posted_again(): void
    {
        $keyId = $this->ids->next()->value;
        $events = $this->app->make(SecurityEvents::class);
        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId.' 2001:db8:26::a');
        $this->runItemsJob();
        $this->travel(1)->hours();

        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId.' 2001:db8:26::b');
        $this->runItemsJob();

        $this->assertCount(2, $this->outbox->to($this->destination), 'The second address is posted while the first is still in the list.');
    }

    public function test_one_source_over_its_limit_for_several_windows_is_posted_once(): void
    {
        $subject = '2001:db8:26::'.dechex(random_int(1, 65535));
        $events = $this->app->make(SecurityEvents::class);
        for ($window = 0; $window < 3; $window++) {
            for ($count = 0; $count < RateLimitSettings::defaultAlertAt(SecurityEventType::OverLimit); $count++) {
                $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, CarbonImmutable::now()->addSeconds(30));
            }
            $this->runItemsJob();
            $this->travel(1)->minutes();
        }

        $this->assertCount(1, $this->outbox->to($this->destination));
    }

    public function test_a_sweep_from_many_sources_is_a_few_posts_and_one_that_counts_the_rest(): void
    {
        $events = $this->app->make(SecurityEvents::class);
        for ($source = 0; $source < TaskSettingNames::DEFAULT_POSTS_PER_RUN + 7; $source++) {
            $subject = '2001:db8:27:'.dechex($source + 1).'::'.dechex(random_int(1, 65535));
            for ($count = 0; $count < RateLimitSettings::defaultAlertAt(SecurityEventType::BadCredential); $count++) {
                $events->countRefusal(SecurityEventType::BadCredential, $subject);
            }
            $this->travel(1)->seconds();
        }

        $this->runItemsJob();
        $this->runItemsJob();
        $texts = array_map(static fn (object $message): string => $message->text, $this->outbox->to($this->destination));

        $this->assertCount(TaskSettingNames::DEFAULT_POSTS_PER_RUN + 1, $texts, 'A run that comes again posts nothing more.');
        $this->assertSame('Security events: 7 more new tasks are waiting.', $texts[TaskSettingNames::DEFAULT_POSTS_PER_RUN]);
        $events->countRefusal(SecurityEventType::KeyNewAddress, $this->ids->next()->value.' 2001:db8:27::1');
        $this->runItemsJob();
        $this->assertCount(TaskSettingNames::DEFAULT_POSTS_PER_RUN + 2, $this->outbox->to($this->destination), 'An item after them is posted as new.');
    }

    public function test_set_to_the_alert_place_the_task_list_posts_each_item_there_and_not_to_its_own_places(): void
    {
        $alerts = $this->transport();
        $alertDestination = 'placeholderAlerts'.$this->ids->next()->value;
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $setting) {
            $values[$name] = $setting->default;
        }
        $this->swap(SettingsReader::class, new StaticSettings([...$values, SystemSettings::ALERT_TRANSPORT => $alerts->id->value, SystemSettings::ALERT_DESTINATION => $alertDestination]));
        $this->app->forgetInstance(SecurityAlerts::class);
        $this->app->forgetInstance(TaskListSettings::class);
        $this->app->forgetInstance(TaskListSummaries::class);
        $taskLists = $this->app->make(TaskListSettings::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);
        $this->assertNotNull($declaration);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): mixed => $taskLists->change($taskLists->of($declaration), null, new TaskListPosting(PostingMode::AlertDestination, []))));
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::KeyNewAddress, $this->ids->next()->value.' 2001:db8:28::1');

        $this->runItemsJob();

        $this->assertSame(['Security events: a new task is waiting.'], array_map(static fn (object $message): string => $message->text, $this->outbox->to($alertDestination)));
        $this->assertSame([], $this->outbox->to($this->destination), 'The destinations it had are no longer its own.');
    }

    public function test_a_post_a_place_refuses_is_logged_at_error_and_the_next_item_is_still_posted(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->outbox->refused = [$this->destination];
        $events = $this->app->make(SecurityEvents::class);
        $events->countRefusal(SecurityEventType::KeyNewAddress, $this->ids->next()->value.' 2001:db8:29::1');
        $this->travel(1)->seconds();
        $events->countRefusal(SecurityEventType::KeyNewAddress, $this->ids->next()->value.' 2001:db8:29::2');

        $this->runItemsJob();

        $errors = array_values(array_filter($log->entries(), static fn (array $line): bool => $line['level'] === 'error'));
        $this->assertCount(2, $errors, 'Each refused post is said, and the second item was still handed over.');
        $this->assertSame('A post to a destination failed and is not sent again', $errors[0]['message']);
        $this->assertSame(TaskListSummaries::NEW_ITEM_KEY, $errors[0]['context']['notificationKey']);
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
