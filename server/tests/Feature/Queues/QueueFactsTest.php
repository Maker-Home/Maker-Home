<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\BackupType;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\NotWorkingReason;
use App\Enums\Queues\QueueRecordType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\System\LogLevel;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Models\Memberships\Membership;
use App\Models\People\ContactPoint;
use App\Services\Backups\BackupRuns;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\BackupWatch;
use App\Services\Integrations\PluginFaults;
use App\Services\JobQueue\StuckJobWatch;
use App\Services\Notifications\DoNotSendList;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Services\System\StoredLog;
use App\Support\ActedBy;
use App\Support\Backups\BackupRunRecord;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicId;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueSettingNames;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\Support\MemoryLogger;

/**
 * The queues this phase has facts for (docs/design.md QUE-3, LOG-5, INT-14, NTF-6, AGE-8, R40), each read
 * from what its part already records: an item comes when its fact holds and goes when it stops, and a
 * logged error or a plugin fault, which has no fact that changes, leaves the system faults queue by
 * age. A take ends with its item: when the same record comes back, it comes back untaken.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class QueueFactsTest extends QueuesTestCase
{
    #[Group('slow')]
    public function test_a_logged_error_and_a_plugin_fault_leave_system_faults_by_age(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $message = 'A sample failure '.$this->ids->next()->value;
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, []));
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Warning, $message.' warned', null, null, []));
        $logged = (string) DB::table('log_entries')->where('message', $message)->value('public_id');
        $warned = (string) DB::table('log_entries')->where('message', $message.' warned')->value('public_id');
        $transport = $this->transport();
        $summary = 'Sample fault '.$this->ids->next()->value;
        $this->app->make(PluginFaults::class)->record($transport, 'send', PluginFaultType::TimedOut, $summary);
        $fault = (string) DB::table('plugin_faults')->where('summary', $summary)->value('public_id');

        $now = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->travel(71)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $later = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->travel(2)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $gone = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);

        $this->assertSame(['type' => 'logEntry', 'id' => $logged], ApiTestCase::withoutTags($now[$logged]['record'] ?? null));
        $this->assertArrayNotHasKey($warned, $now, 'Only an error is a fault.');
        $this->assertSame(['type' => 'pluginFault', 'id' => $fault], ApiTestCase::withoutTags($now[$fault]['record'] ?? null));
        $this->assertArrayHasKey($logged, $later);
        $this->assertArrayHasKey($fault, $later);
        $this->assertArrayNotHasKey($logged, $gone, 'Gone after the hours the setting gives.');
        $this->assertArrayNotHasKey($fault, $gone);
        $this->callers->proveSecondFactor($manager['session']);
        $listed = $this->callOperation('GET', '/api/v1/logEntries?id='.$logged, headers: $manager['headers']);
        $listed->assertStatus(200);
        $this->assertAnswersAsDeclared($listed);
        $this->assertSame([$logged], array_column((array) $listed->json('items'), 'id'), 'The item leads to its line: listLogEntries gives the line that id, and finds it by it.');
        $this->assertSame($message, $listed->json('items.0.message'));
    }

    #[Group('slow')]
    public function test_a_plugin_fault_shows_once_as_the_fault_and_not_again_as_the_error_it_logged(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginFaults::class);
        $summary = 'Sample fault '.$this->ids->next()->value;

        $this->app->make(PluginFaults::class)->record($this->transport(), 'send', PluginFaultType::Threw, $summary);
        $fault = (string) DB::table('plugin_faults')->where('summary', $summary)->value('public_id');
        $line = $log->entries()[count($log->entries()) - 1] ?? null;
        $this->assertNotNull($line);
        $this->assertSame($fault, $line['context'][PluginFaults::LOGGED_FAULT_ID] ?? null, 'The error line names its fault.');
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $line['message'], null, null, $line['context']));
        $stored = (string) DB::table('log_entries')->where('context', 'like', '%'.$fault.'%')->value('public_id');

        $items = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->assertArrayHasKey($fault, $items);
        $this->assertArrayNotHasKey($stored, $items);
    }

    public function test_an_item_of_security_events_gives_its_counts_and_what_they_were_counted_against_only_to_a_worker_who_may_see_limits(): void
    {
        $manager = $this->manager();
        $limits = $this->signedIn([Area::System->value => Level::View]);
        $blind = $this->signedIn();
        $this->giveQueue(QueueKey::SecurityEvents, [$limits['role'], $blind['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfHour()->addMinutes(5));
        $subject = '198.51.100.'.random_int(1, 254).' '.$this->ids->next()->value;
        $times = $this->app->make(SettingsReader::class)->integer(RateLimitSettings::alertAt(SecurityEventType::BadCredential)) + 1;
        $events = $this->app->make(SecurityEvents::class);
        foreach (range(1, $times) as $counted) {
            $events->countRefusal(SecurityEventType::BadCredential, $subject);
        }
        $id = $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::BadCredential, null, null, $subject)?->value;
        $this->assertIsString($id);

        $seen = $this->itemsOf(QueueKey::SecurityEvents, $limits['headers'])[$id] ?? null;
        $hidden = $this->itemsOf(QueueKey::SecurityEvents, $blind['headers'])[$id] ?? null;

        $counts = ['type' => 'badCredential', 'rateLimitClass' => null, 'countedBy' => null, 'count' => $times];
        $this->assertIsArray($seen);
        $this->assertSame(['type' => 'securityEvent', 'id' => $id], ApiTestCase::withoutTags($seen['record']));
        $this->assertSame([...$counts, 'subject' => $subject], ApiTestCase::withoutTags($seen['securityEvent']));
        $this->assertIsArray($hidden);
        $this->assertSame([...$counts, 'subject' => null], ApiTestCase::withoutTags($hidden['securityEvent']), 'What it was counted against is for a caller who may see what is limited.');
        $this->assertNull($seen['pluginId']);
        $this->assertNull($seen['staleBackup']);
    }

    #[Group('slow')]
    public function test_a_plugin_fault_names_its_plugin_and_a_logged_error_says_it_is_no_backup_watchs_only_to_a_worker_who_may_see_them(): void
    {
        $manager = $this->manager();
        $viewer = $this->signedIn([Area::System->value => Level::View]);
        $blind = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$viewer['role'], $blind['role']], $manager['headers']);
        $message = 'A sample failure '.$this->ids->next()->value;
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, []));
        $logged = (string) DB::table('log_entries')->where('message', $message)->value('public_id');
        $transport = $this->transport();
        $summary = 'Sample fault '.$this->ids->next()->value;
        $this->app->make(PluginFaults::class)->record($transport, 'send', PluginFaultType::TimedOut, $summary);
        $fault = (string) DB::table('plugin_faults')->where('summary', $summary)->value('public_id');

        $seen = $this->itemsOf(QueueKey::SystemFaults, $viewer['headers']);
        $hidden = $this->itemsOf(QueueKey::SystemFaults, $blind['headers']);

        $this->assertSame($transport->id->value, $seen[$fault]['pluginId']);
        $this->assertNull($seen[$fault]['staleBackup'], 'Only a line of the log is or is not the backup watch\'s.');
        $this->assertFalse($seen[$logged]['staleBackup']);
        $this->assertNull($seen[$logged]['pluginId']);
        $this->assertNull($seen[$logged]['securityEvent']);
        $this->assertArrayHasKey($fault, $hidden);
        $this->assertNull($hidden[$fault]['pluginId'], 'The plugin is for a caller who may see plugins.');
        $this->assertNull($hidden[$logged]['staleBackup'], 'The mark is for a caller who may see backups.');
    }

    public function test_a_person_whose_email_is_refused_and_who_has_no_other_channel_is_unreachable_until_a_chat_account_works(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::Unreachable, [$worker['role']], $manager['headers']);
        $person = $this->people->person();
        $reachable = $this->people->person();
        $email = (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('type', 'email')->value('value');
        $chat = $this->transport(['carriesChat']);

        $before = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($email, NotWorkingReason::Bounced, null)));
        $listed = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);
        DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->tie($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Hand));
        $tied = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);

        $this->assertArrayNotHasKey($person->public_id, $before);
        $this->assertSame(['type' => 'person', 'id' => $person->public_id], ApiTestCase::withoutTags($listed[$person->public_id]['record'] ?? null));
        $this->assertArrayNotHasKey($reachable->public_id, $listed);
        $this->assertArrayNotHasKey($person->public_id, $tied, 'A chat account that works reaches them.');
    }

    public function test_the_address_that_counts_for_unreachable_is_the_one_messages_are_sent_to(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::Unreachable, [$worker['role']], $manager['headers']);
        $records = $this->app->make(PersonRecords::class);
        $listedSecond = $this->people->withSignIn();
        $listedSignIn = $this->people->withSignIn();
        $list = $this->app->make(DoNotSendList::class);
        $this->assertTrue(DB::transaction(fn (): bool => $list->add((string) $records->messageEmail($listedSecond)?->value, NotWorkingReason::Bounced, null)));
        $this->assertTrue(DB::transaction(fn (): bool => $list->add((string) $this->app->make(SignInAddresses::class)->of($listedSignIn)?->value, NotWorkingReason::Bounced, null)));

        $items = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);

        $this->assertArrayNotHasKey($listedSecond->public_id, $items, 'An unconfirmed second address is sent nothing, so its listing reaches nobody (MEM-21).');
        $this->assertArrayHasKey($listedSignIn->public_id, $items, 'Their messages go to the sign-in address, which is listed.');
    }

    public function test_a_young_person_leaves_guardian_missing_on_turning_18(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian(17);

        $this->assertArrayHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']));
        $this->travel(366)->days();
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::GuardianMissing)?->reader();
        $this->assertNotNull($reader);
        $this->assertNotContains($minor->public_id, array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $reader->items()), 'Signed-in tokens end within the year, so the reader is asked directly.');
    }

    public function test_a_young_person_whose_guardian_is_added_and_then_removed_comes_back_untaken(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $minor = $this->minorWithoutGuardian(15);
        $this->travel(1)->minutes();
        $this->callOperationFromRead('PUT', '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/taker', headers: $worker['headers'])->assertStatus(200);

        $this->travel(1)->minutes();
        $guardian = $this->addGuardian($minor);
        $left = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);
        $this->travel(1)->minutes();
        $this->assertTrue($this->app->make(Guardianships::class)->remove($guardian, $minor));
        $back = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);

        $this->assertArrayNotHasKey($minor->public_id, $left);
        $this->assertArrayHasKey($minor->public_id, $back);
        $this->assertNull($back[$minor->public_id]['takenBy'], 'The take ended when the item left.');
    }

    public function test_a_quiet_key_is_an_item_until_it_calls_and_comes_back_untaken_when_it_goes_quiet_again(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::GoneQuiet, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => ['system.integrationKey.view'], 'heartbeatIntervalSeconds' => 600], $manager['headers']);
        $made->assertStatus(201);
        $keyId = (string) $made->json('integrationKey.id');
        $key = ['MH-Integration-Key' => (string) $made->json('key')];
        $taker = '/api/v1/queues/goneQuiet/items/'.$keyId.'/taker';

        $this->travel(9)->minutes();
        $this->assertArrayNotHasKey($keyId, $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']), 'Not quiet within its time.');
        $this->travel(3)->minutes();
        $quiet = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);
        $this->callOperationFromRead('PUT', $taker, headers: $worker['headers'])->assertStatus(200);
        $this->travel(1)->minutes();
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $key)->assertStatus(200);
        $heard = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);
        $this->callOperationFromRead('PUT', $taker, headers: $worker['headers'])->assertStatus(404);
        $this->travel(12)->minutes();
        $again = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);

        $this->assertSame(['type' => 'integrationKey', 'id' => $keyId], ApiTestCase::withoutTags($quiet[$keyId]['record'] ?? null));
        $this->assertArrayNotHasKey($keyId, $heard, 'It left when it called.');
        $this->assertArrayHasKey($keyId, $again);
        $this->assertNull($again[$keyId]['takenBy'], 'The take ended when the item left.');
    }

    public function test_an_unreachable_person_who_comes_back_after_the_take_s_time_comes_back_untaken(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::Unreachable, [$worker['role']], $manager['headers']);
        $person = $this->people->person();
        $email = (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('type', 'email')->value('value');
        $chat = $this->transport(['carriesChat']);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($email, NotWorkingReason::Bounced, null)));
        $this->callOperationFromRead('PUT', '/api/v1/queues/unreachable/items/'.$person->public_id.'/taker', headers: $worker['headers'])->assertStatus(200);
        $accounts = $this->app->make(ChatAccounts::class);
        DB::transaction(fn (): mixed => $accounts->tie($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Hand));

        $this->travel(QueueSettingNames::DEFAULT_TAKE_SECONDS + 1)->seconds();
        $this->assertTrue(DB::transaction(fn (): bool => $accounts->untie($person, $chat)));
        $worker = [...$worker, ...$this->callers->admin($worker['person'])];
        $back = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);

        $this->assertArrayHasKey($person->public_id, $back);
        $this->assertNull($back[$person->public_id]['takenBy'], 'The old take has lapsed.');
    }

    public function test_guardian_missing_lists_members_only(): void
    {
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::GuardianMissing)?->reader();
        $this->assertNotNull($reader);
        $memberships = $this->app->make(MembershipFixture::class);
        $nonmember = $this->people->person(12);
        $ended = $this->people->person(13);
        $this->assertInstanceOf(Membership::class, $this->app->make(Memberships::class)->assign($ended, $memberships->plan(), 'Sample assignment.', $memberships->day(1), ActedBy::person($this->people->person(50))));
        $member = $this->minorWithoutGuardian(14);
        $family = $memberships->family();
        $this->assertTrue($this->app->make(Guardianships::class)->remove($family['payer'], $family['minor']));

        $this->travel(3)->days();
        $listed = array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $reader->items());

        $this->assertContains($member->public_id, $listed);
        $this->assertContains($family['minor']->public_id, $listed, 'A child on a household\'s membership is a member.');
        $this->assertNotContains($nonmember->public_id, $listed, 'A young person who is no member is not listed.');
        $this->assertNotContains($ended->public_id, $listed, 'Nor one whose membership has ended.');
        $this->assertNull($reader->find($nonmember->publicId()));
        $this->assertSame($member->public_id, $reader->find($member->publicId())?->recordId->value);
    }

    public function test_a_child_on_record_given_a_place_in_a_household_with_an_older_membership_is_an_item_since_the_place_began(): void
    {
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::GuardianMissing)?->reader();
        $this->assertNotNull($reader);
        $child = $this->people->person(9);
        $family = $this->app->make(MembershipFixture::class)->family();
        $this->travel(3)->days();
        $placed = CarbonImmutable::now();

        $this->assertTrue($this->app->make(Households::class)->add($family['household'], $child));

        $fact = $reader->find($child->publicId());
        $this->assertNotNull($fact, 'A child on a household\'s membership is a member.');
        $this->assertGreaterThanOrEqual($placed->getTimestamp(), $fact->since->getTimestamp(), 'Covered since the place began, not since the household\'s membership was made.');
    }

    #[Group('slow')]
    public function test_a_stale_backup_stays_in_system_faults_while_it_is_stale_and_its_line_shows_once(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        // Far enough ahead that any good backup another test made is long stale. Another test may have
        // reported this staleness already; the watch then reports nothing more, and its line is the one.
        $this->travelTo(CarbonImmutable::now()->addYears(2)->startOfMinute());
        $this->app->make(BackupWatch::class)->check();
        $state = $this->app->make(BackupStatus::class)->now();
        $line = (string) DB::table('log_entries')->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_STALE_BACKUP.'"%')
            ->where('context', 'like', '%"'.SystemFaults::STALE_BACKUP_OF.'":"'.SystemFaults::staleBackupOf($state).'"%')->orderByDesc('id')->value('public_id');
        $this->assertNotSame('', $line, 'The staleness is reported in the stored log.');
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::SystemFaults)?->reader();
        $this->assertNotNull($reader);
        $ids = static fn (): array => array_map(static fn (QueueFact $fact): string => $fact->type->value.':'.$fact->recordId->value, $reader->items());

        $this->travel(QueueSettingNames::DEFAULT_FAULT_HOURS + 1)->hours();
        $stillStale = $ids();
        $staleItem = PublicId::fromText($line) instanceof PublicId ? $reader->find(PublicId::fromText($line)) : null;
        DB::beginTransaction();
        try {
            $now = CarbonImmutable::now()->toDateTimeImmutable();
            $this->app->make(BackupRuns::class)->record(new BackupRunRecord('sampleBatch'.$this->ids->next()->value, BackupRunType::Backup, BackupType::Database, BackupOutcome::Succeeded, $now, $now, name: 'sample', destination: 'sample'));
            $fresh = $ids();
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, count(array_keys($stillStale, 'logEntry:'.$line, true)), 'Past the hours an error stays, while the backup is stale, its line is there, once.');
        $this->assertTrue($staleItem?->staleBackup, 'The item says it is the backup watch\'s line, which Backups shows.');
        $this->assertNotContains('logEntry:'.$line, $fresh, 'It leaves with a good backup.');
    }

    public function test_a_job_held_too_long_is_a_fault_while_it_is_held_and_its_report_shows_once(): void
    {
        $queue = 'queuesTest'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('held'.$this->ids->next()->value))->onQueue($queue)));
        $id = QueuedJobFacts::fromPayload((array) json_decode((string) DB::table('jobs')->where('queue', $queue)->value('payload'), true))?->id;
        $this->assertIsString($id);
        $held = $this->app->make(QueueFactory::class)->connection()->pop($queue);
        $this->assertNotNull($held, 'A worker holds it.');
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::SystemFaults)?->reader();
        $this->assertNotNull($reader);

        $this->travel(StuckJobWatch::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->assertGreaterThanOrEqual(1, $this->app->make(StuckJobWatch::class)->check(), 'The watch reports it.');
        $this->travel(QueueSettingNames::DEFAULT_FAULT_HOURS + 1)->hours();
        $stuck = $reader->find(PublicId::fromText($id) instanceof PublicId ? PublicId::fromText($id) : $this->ids->next());
        $report = (string) DB::table('log_entries')->where('context', 'like', '%'.$id.'%')->where('level', 'error')->value('public_id');
        $items = array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $reader->items());
        $held->delete();
        $after = $reader->find(PublicId::fromText($id) instanceof PublicId ? PublicId::fromText($id) : $this->ids->next());

        $this->assertSame(QueueRecordType::JobQueueItem, $stuck?->type, 'Still held, it is still a fault, past the hours an error stays.');
        $this->assertNotContains($report, $items, 'The watch\'s report is not a second item.');
        $this->assertNull($after, 'It leaves when its worker lets it go.');
    }

    #[Group('slow')]
    public function test_a_built_in_job_that_throws_is_one_item_its_error_line_and_leads_to_it(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        $job = 'queuesTest.sample'.$this->ids->next()->value;
        $task = $this->app->make(Schedule::class)->call(static fn (): bool => true)->name($job);
        $failure = new \RuntimeException('The sample built-in job failed '.$this->ids->next()->value.'.');
        $events = $this->app->make(EventDispatcher::class);

        // As the scheduler's run does: the run starts, fails, and Laravel's handler reports the failure.
        $events->dispatch(new ScheduledTaskStarting($task));
        $events->dispatch(new ScheduledTaskFailed($task, $failure));
        $this->app->make(ExceptionHandler::class)->report($failure);
        $listed = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);

        $run = (string) DB::table('scheduler_runs')->where('job', $job)->where('state', 'failed')->value('public_id');
        $line = (string) DB::table('log_entries')->where('message', $failure->getMessage())->where('level', 'error')->value('public_id');
        $this->assertNotSame('', $run, 'The run is recorded as failed.');
        $this->assertArrayNotHasKey($run, $listed, 'The run is not a second item.');
        $this->assertSame(['type' => 'logEntry', 'id' => $line], ApiTestCase::withoutTags($listed[$line]['record'] ?? null), 'The item is the error, which listLogEntries reads by its id.');
        $this->callOperation('GET', '/api/v1/logEntries?id='.$line, headers: $manager['headers'])->assertStatus(200)->assertJsonPath('items.0.message', $failure->getMessage());
    }

    public function test_the_report_of_a_queued_jobs_failed_try_is_not_an_item(): void
    {
        $queue = 'queuesTest'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('tried'.$this->ids->next()->value))->onQueue($queue)));
        $held = $this->app->make(QueueFactory::class)->connection()->pop($queue);
        $this->assertNotNull($held);
        $failure = new \RuntimeException('A sample try failed '.$this->ids->next()->value.'.');
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::SystemFaults)?->reader();
        $this->assertNotNull($reader);

        // As the worker does: it announces the try's failure, and Laravel's handler reports it.
        $this->app->make(EventDispatcher::class)->dispatch(new JobExceptionOccurred('database', $held, $failure));
        $this->app->make(ExceptionHandler::class)->report($failure);
        $held->delete();

        $line = (string) DB::table('log_entries')->where('message', $failure->getMessage())->where('level', 'error')->value('public_id');
        $lineId = PublicId::fromText($line);
        $this->assertInstanceOf(PublicId::class, $lineId, 'The try is still in the log.');
        $this->assertNull($reader->find($lineId), 'A try is not an item; the job is, once it fails for good.');
    }

    /**
     * Call an operation, as the base class does, and forget the integration keys' form requests too.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ListIntegrationKeysRequest::class, MakeIntegrationKeyRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }
}
