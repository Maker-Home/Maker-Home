<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\Tasks\TaskRecordType;
use App\Enums\WorkingTable;
use App\Jobs\IntegrationKeys\PurgeKeyAddresses;
use App\Jobs\IntegrationKeys\RaiseUnusualKeyVolumes;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\KeyUnusualUses;
use App\Services\IntegrationKeys\KeyVolumes;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\CursorPager;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use App\Support\Tasks\TaskFact;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\FailingRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * The daily counts of each key's calls, read and kept (docs/design.md SEC-28, PRM-12, D154): a key whose
 * calls on a day just ended pass the factor times its own recent days counts a security event of its own
 * type, once for that key and day however often the job runs, and a system admin is given it in the
 * security events task list as an item about the key, with the key named in the log; a day the job did not
 * run is judged by the next run; the norm is the key's days that had a call, so a key that runs once a
 * fortnight is held to its own runs; a key with too few days of history, and a day within the factor,
 * raise nothing; an address the key has not called from within the keep days is new again, and named in
 * the log, and an address whose event could not be counted is not seen, so its next call alerts; the
 * key's answer gives its newest twenty unusual uses, cut where they are read; and the rows older than the
 * setting keeps them are purged, but never a key's newest day before the days the alert still judges, its
 * first day, or a row the alert still reads, a second purge removing nothing more, so a key back after a
 * long quiet is judged against its last run with the two jobs in the order the schedule runs them.
 * Both jobs are scheduled daily by the part's service provider.
 */
final class KeyVolumeAlertTest extends IntegrationKeysTestCase
{
    public function test_a_day_far_above_the_keys_own_days_counts_one_event_however_often_the_job_runs(): void
    {
        $start = now()->utc()->startOfDay()->subDays(30);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        for ($day = 0; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($key, 2);
        }
        $this->travelTo($start->copy()->addDays(8)->addHours(9));
        $this->calls($key, 21);
        $judged = $start->copy()->addDays(8)->format('Y-m-d');

        $this->travelTo($start->copy()->addDays(9)->addMinutes(5));
        $this->runVolumes();
        $this->runVolumes();
        $this->travel(3)->hours();
        $this->runVolumes();

        $this->assertSame([1], $this->volumeEvents($key, $judged));
        $this->assertSame($judged, DB::table('key_activity')->where('integration_key_id', $key->id)->value('volume_alerted_on'));
    }

    public function test_a_day_within_the_factor_and_a_key_with_too_little_history_raise_nothing(): void
    {
        $start = now()->utc()->startOfDay()->subDays(60);
        $this->travelTo($start->copy()->addHours(9));
        $steady = $this->key();
        $young = $this->key();
        for ($day = 0; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($steady, 2);
        }
        for ($day = 2; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($young, 1);
        }
        $this->travelTo($start->copy()->addDays(8)->addHours(9));
        $this->calls($steady, 20);
        $this->calls($young, 40);
        $judged = $start->copy()->addDays(8)->format('Y-m-d');

        $this->travelTo($start->copy()->addDays(9)->addMinutes(5));
        $this->runVolumes();

        $this->assertSame([], $this->volumeEvents($steady, $judged), 'Twenty calls is ten times two, and not past it.');
        $this->assertSame([], $this->volumeEvents($young, $judged), 'Six days of history are too few to judge.');

        $this->travelTo($start->copy()->addDays(9)->addHours(9));
        $this->calls($steady, 41);
        $this->travelTo($start->copy()->addDays(10)->addMinutes(5));
        $this->runVolumes();
        $this->assertSame([1], $this->volumeEvents($steady, $start->copy()->addDays(9)->format('Y-m-d')), 'Over the nine days before, the day of twenty among them, the norm is four a day.');
    }

    public function test_an_unusual_volume_is_an_item_about_the_key_in_the_security_events_task_list_and_named_in_the_log(): void
    {
        $start = now()->utc()->startOfDay()->subDays(30);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        for ($day = 0; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($key, 2);
        }
        $this->travelTo($start->copy()->addDays(8)->addHours(9));
        $this->calls($key, 21);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->travelTo($start->copy()->addDays(9)->addMinutes(5));
        $this->runVolumes();

        $items = array_values(array_filter($this->app->make(SecurityAlerts::class)->items(), static fn (TaskFact $fact): bool => $fact->recordId->value === $key->public_id));
        $this->assertCount(1, $items);
        $this->assertSame(TaskRecordType::IntegrationKey, $items[0]->type);
        $named = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['integrationKeyId'] ?? null) === $key->public_id));
        $this->assertCount(1, $named);
        $this->assertSame($start->copy()->addDays(8)->format('Y-m-d'), $named[0]['context']['day']);
    }

    public function test_a_day_the_job_did_not_run_is_judged_by_the_next_run(): void
    {
        $start = now()->utc()->startOfDay()->subDays(40);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        for ($day = 0; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($key, 2);
        }
        $this->travelTo($start->copy()->addDays(8)->addHours(9));
        $this->calls($key, 21);
        $this->travelTo($start->copy()->addDays(10)->addHours(9));
        $this->calls($key, 2);

        $this->travelTo($start->copy()->addDays(12)->addMinutes(5));
        $this->runVolumes();
        $this->runVolumes();

        $this->assertSame([1], $this->volumeEvents($key, $start->copy()->addDays(8)->format('Y-m-d')), 'The runs of the two days after it were missed.');
    }

    public function test_a_key_that_runs_every_other_week_is_held_to_its_own_runs(): void
    {
        $start = now()->utc()->startOfDay()->subDays(100);
        $this->travelTo($start->copy()->addHours(9));
        $fortnightly = $this->key();
        $heavier = $this->key();
        foreach ([0, 14, 28] as $day) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($fortnightly, 30);
            $this->calls($heavier, 30);
        }
        $this->travelTo($start->copy()->addDays(42)->addHours(9));
        $this->calls($fortnightly, 30);
        $this->calls($heavier, 301);
        $judged = $start->copy()->addDays(42)->format('Y-m-d');

        $this->travelTo($start->copy()->addDays(43)->addMinutes(5));
        $this->runVolumes();

        $this->assertSame([], $this->volumeEvents($fortnightly, $judged), 'Thirty calls a run, as its runs have always been.');
        $this->assertSame([1], $this->volumeEvents($heavier, $judged), 'Past ten times its thirty a run.');
    }

    public function test_a_key_that_runs_once_a_month_is_held_to_its_last_run(): void
    {
        $start = now()->utc()->startOfDay()->subDays(100);
        $this->travelTo($start->copy()->addHours(9));
        $monthly = $this->key();
        $heavier = $this->key();
        foreach ([0, 31] as $day) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($monthly, 30);
            $this->calls($heavier, 30);
        }
        $this->travelTo($start->copy()->addDays(62)->addHours(9));
        $this->calls($monthly, 30);
        $this->calls($heavier, 301);
        $judged = $start->copy()->addDays(62)->format('Y-m-d');

        $this->travelTo($start->copy()->addDays(63)->addMinutes(5));
        $this->runVolumes();

        $this->assertSame([], $this->volumeEvents($monthly, $judged), 'Thirty calls, as its last run a month before.');
        $this->assertSame([1], $this->volumeEvents($heavier, $judged), 'Past ten times its last run.');
    }

    public function test_the_history_reads_the_first_day_before_it_and_no_call_before_it(): void
    {
        $start = now()->utc()->startOfDay()->subDays(100);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        $this->calls($key, 1000);
        foreach ([37, 38, 39] as $day) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($key, 2);
        }
        $this->travelTo($start->copy()->addDays(40)->addHours(9));
        $this->calls($key, 21);

        $this->travelTo($start->copy()->addDays(41)->addMinutes(5));
        $this->runVolumes();

        $this->assertSame([1], $this->volumeEvents($key, $start->copy()->addDays(40)->format('Y-m-d')), 'Its first day, forty days before, gives it its whole history, and the thousand calls of that day are outside it.');
    }

    public function test_old_rows_are_purged_but_for_a_keys_newest_day_and_its_first_day(): void
    {
        $keep = IntegrationKeySettings::DEFAULT_ADDRESS_KEEP_DAYS;
        $today = now()->utc()->startOfDay();
        $this->travelTo($today->copy()->subDays($keep + 10));
        $key = $this->key();
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays($keep + 5));
        $this->calls($key, 1);
        $this->calls($key, 1, '198.51.100.77');
        $this->travelTo($today->copy()->subDays($keep));
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays(3));
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays($keep + 30));
        $quiet = $this->key();
        $this->calls($quiet, 1);
        $this->travelTo($today->copy()->subDays($keep + 20));
        $this->calls($quiet, 1);
        $this->travelTo($today->copy()->subDays($keep + 15));
        $this->calls($quiet, 1);
        $this->calls($quiet, 1, '198.51.100.77');

        $this->travelTo($today->copy()->addHours(1));
        $this->app->call([new PurgeKeyAddresses, 'handle']);
        $kept = [$this->days($key), $this->days($quiet)];
        $this->app->call([new PurgeKeyAddresses, 'handle']);

        $this->assertSame([
            $today->copy()->subDays($keep + 10)->format('Y-m-d'),
            $today->copy()->subDays($keep)->format('Y-m-d'),
            $today->copy()->subDays(3)->format('Y-m-d'),
        ], $kept[0], 'The first day and the rows the setting keeps: an address not called from again is forgotten.');
        $this->assertSame([
            $today->copy()->subDays($keep + 30)->format('Y-m-d'),
            $today->copy()->subDays($keep + 15)->format('Y-m-d').' 198.51.100.77',
            $today->copy()->subDays($keep + 15)->format('Y-m-d'),
        ], $kept[1], 'A key quiet for longer than the setting keeps its first day and its newest.');
        $this->assertSame($kept, [$this->days($key), $this->days($quiet)]);
    }

    public function test_an_address_not_called_from_within_the_keep_days_is_new_again(): void
    {
        $keep = IntegrationKeySettings::DEFAULT_ADDRESS_KEEP_DAYS;
        $today = now()->utc()->startOfDay();
        $this->travelTo($today->copy()->subDays($keep + 50));
        $key = $this->key();
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays($keep + 40));
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays($keep - 1));
        $this->calls($key, 1, '198.51.100.79');
        $this->travelTo($today->copy()->addHours(1));
        $this->app->call([new PurgeKeyAddresses, 'handle']);
        $lately = $this->newAddressEvents($key, '198.51.100.79');
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(KeyAddresses::class);

        $this->calls($key, 1);
        $this->assertSame(1, $this->newAddressEvents($key, '203.0.113.40'), 'It last called from there before the keep days: the address is forgotten.');
        $this->calls($key, 1, '198.51.100.79');
        $this->assertSame($lately, $this->newAddressEvents($key, '198.51.100.79'), 'It called from there within the keep days.');
        $this->calls($key, 1, '198.51.100.80');
        $this->assertSame(1, $this->newAddressEvents($key, '198.51.100.80'));
        $named = array_values(array_map(
            static fn (array $entry): mixed => $entry['context']['address'] ?? null,
            array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['integrationKeyId'] ?? null) === $key->public_id),
        ));
        $this->assertSame(['203.0.113.40', '198.51.100.80'], $named, 'Each new address is in the log with the key.');
    }

    public function test_a_new_address_whose_event_fails_to_be_counted_is_not_seen_and_its_next_call_alerts(): void
    {
        $key = $this->key();
        $this->calls($key, 1);
        $failingEvents = new SecurityEvents(
            $this->app->make(WorkingStore::class),
            $this->app->make(ClockInterface::class),
            $this->app->make(CursorPager::class),
            new PublicIdGenerator(new FailingRandomSource),
        );
        $failing = new KeyAddresses(
            $this->app->make(WorkingStore::class),
            $failingEvents,
            $this->app->make(ClockInterface::class),
            $this->app->make(SettingsReader::class),
            $this->app->make(LoggerInterface::class),
            $this->app->make(ConnectionResolverInterface::class),
            $this->app->make(NamedLock::class),
        );

        try {
            $failing->count($key, '198.51.100.90');
            $this->fail('The event\'s write was to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The random source failed.', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('key_addresses')->where('integration_key_id', $key->id)->where('address', '198.51.100.90')->count(), 'The address is not seen without its event.');
        $this->calls($key, 1, '198.51.100.90');
        $this->assertSame(1, $this->newAddressEvents($key, '198.51.100.90'), 'The next call from there alerts.');
    }

    public function test_a_keys_answer_gives_its_recent_unusual_uses(): void
    {
        $start = now()->utc()->startOfDay()->subDays(30);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        for ($day = 0; $day < 8; $day++) {
            $this->travelTo($start->copy()->addDays($day)->addHours(9));
            $this->calls($key, 2);
        }
        $this->travelTo($start->copy()->addDays(8)->addHours(9));
        $this->calls($key, 21);
        $this->travelTo($start->copy()->addDays(9)->addMinutes(5));
        $this->runVolumes();
        $this->travelTo($start->copy()->addDays(9)->addHours(2));
        $this->calls($key, 1, '198.51.100.81');
        $other = $this->key();
        $this->calls($other, 1);
        $this->calls($other, 1, '198.51.100.82');
        $admin = $this->admin();

        $answer = $this->callOperation('GET', '/api/v1/integrationKeys/'.$key->public_id, headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([
            ['type' => 'newAddress', 'address' => '198.51.100.81', 'day' => null, 'at' => $start->copy()->addDays(9)->addHours(2)->format('Y-m-d\TH:i:s\Z')],
            ['type' => 'unusualVolume', 'address' => null, 'day' => $start->copy()->addDays(8)->format('Y-m-d'), 'at' => $start->copy()->addDays(9)->addMinutes(5)->format('Y-m-d\TH:i:s\Z')],
        ], ApiTestCase::withoutTags($answer->json('unusualUses')));
        $listed = $this->callOperation('GET', '/api/v1/integrationKeys?limit=200', headers: $admin['headers'])->assertStatus(200)->json('items');
        $byId = array_column($listed, 'unusualUses', 'id');
        $this->assertCount(2, $byId[$key->public_id]);
        $this->assertSame(['198.51.100.82'], array_column($byId[$other->public_id], 'address'), 'Each key is given its own.');
    }

    public function test_a_key_counted_from_many_addresses_is_read_and_answered_its_newest_twenty_only(): void
    {
        $start = now()->utc()->startOfMinute()->subDays(2);
        $busy = $this->key();
        $other = $this->key();
        $events = $this->app->make(SecurityEvents::class);
        for ($i = 1; $i <= KeyUnusualUses::MOST + 5; $i++) {
            $this->travelTo($start->copy()->addMinutes($i));
            $events->countRefusal(SecurityEventType::KeyNewAddress, $busy->public_id.' 198.51.100.'.$i);
        }
        $this->travelTo($start->copy()->addHours(2));
        $events->countRefusal(SecurityEventType::KeyNewAddress, $other->public_id.' 192.0.2.7');
        $types = [SecurityEventType::KeyNewAddress, SecurityEventType::KeyUnusualVolume];

        $fetched = $events->aboutKeys($types, [$busy->public_id, $other->public_id], KeyUnusualUses::MOST);

        $this->assertCount(KeyUnusualUses::MOST + 1, $fetched, 'Twenty of the busy key and one of the other are read, and no more.');
        $busyRows = array_values(array_filter($fetched, static fn (\stdClass $row): bool => str_starts_with((string) $row->subject, $busy->public_id.' ')));
        $this->assertSame($busy->public_id.' 198.51.100.'.(KeyUnusualUses::MOST + 5), $busyRows[0]->subject, 'The newest first.');
        $this->assertSame($busy->public_id.' 198.51.100.6', $busyRows[KeyUnusualUses::MOST - 1]->subject, 'The five oldest are not read.');
        $answer = $this->callOperation('GET', '/api/v1/integrationKeys/'.$busy->public_id, headers: $this->admin()['headers'])->assertStatus(200);
        $addresses = array_column($answer->json('unusualUses'), 'address');
        $this->assertCount(KeyUnusualUses::MOST, $addresses);
        $this->assertSame('198.51.100.'.(KeyUnusualUses::MOST + 5), $addresses[0]);
        $this->assertNotContains('192.0.2.7', $addresses);
    }

    public function test_a_short_keep_setting_never_purges_a_row_the_volume_alert_reads(): void
    {
        $settings = $this->staticSettings();
        $settings->set(IntegrationKeySettings::ADDRESS_KEEP_DAYS, 3);
        $readFor = KeyVolumes::daysKept(IntegrationKeySettings::DEFAULT_VOLUME_HISTORY_DAYS);
        $today = now()->utc()->startOfDay();
        $this->travelTo($today->copy()->subDays($readFor + 20));
        $key = $this->key();
        $this->calls($key, 1);
        foreach ([$readFor + 5, $readFor, 10] as $back) {
            $this->travelTo($today->copy()->subDays($back));
            $this->calls($key, 1);
        }

        $this->travelTo($today->copy()->addHours(1));
        $this->app->call([new PurgeKeyAddresses, 'handle']);

        $this->assertSame([
            $today->copy()->subDays($readFor + 20)->format('Y-m-d'),
            $today->copy()->subDays($readFor)->format('Y-m-d'),
            $today->copy()->subDays(10)->format('Y-m-d'),
        ], $this->days($key));
    }

    public function test_a_key_back_after_a_long_quiet_is_judged_against_its_last_run_with_the_jobs_in_their_scheduled_order(): void
    {
        $start = now()->utc()->startOfDay()->subDays(230);
        $this->travelTo($start->copy()->addHours(9));
        $key = $this->key();
        $this->calls($key, 1);
        $this->travelTo($start->copy()->addDays(100)->addHours(9));
        $this->calls($key, 30);
        $this->travelTo($start->copy()->addDays(101)->addMinutes(5));
        $this->runDailyJobs();
        $this->travelTo($start->copy()->addDays(150)->addMinutes(5));
        $this->runDailyJobs();
        $this->travelTo($start->copy()->addDays(200)->addHours(9));
        $this->calls($key, 30);

        $this->travelTo($start->copy()->addDays(201)->addMinutes(5));
        $this->runDailyJobs();

        $this->assertSame([], $this->volumeEvents($key, $start->copy()->addDays(200)->format('Y-m-d')), 'Thirty calls, as its last run a hundred days before, and not ten times its first day\'s one.');
        $this->assertContains($start->copy()->addDays(100)->format('Y-m-d'), $this->days($key), 'Its last run is kept until its next is judged.');
    }

    public function test_both_jobs_are_scheduled_daily(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        foreach ([PurgeKeyAddresses::class, RaiseUnusualKeyVolumes::class] as $job) {
            $found = array_values(array_filter($events, static fn (Event $event): bool => $event->description === $job));
            $this->assertCount(1, $found, $job);
            $this->assertSame('0 0 * * *', $found[0]->expression, $job);
        }
    }

    /**
     * A general key, made now.
     */
    private function key(): IntegrationKey
    {
        return $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next())->key;
    }

    /**
     * Count calls of a key now, from one address.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  int  $calls  How many.
     * @param  string  $address  Where from.
     */
    private function calls(IntegrationKey $key, int $calls, string $address = '203.0.113.40'): void
    {
        $addresses = $this->app->make(KeyAddresses::class);
        for ($i = 0; $i < $calls; $i++) {
            $addresses->count($key, $address);
        }
    }

    /**
     * The settings as declared, bound so that a test can change one.
     */
    private function staticSettings(): StaticSettings
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $settings);

        return $settings;
    }

    /**
     * The count of the new-address events of a key and an address.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  string  $address  The address.
     */
    private function newAddressEvents(IntegrationKey $key, string $address): int
    {
        return (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::KeyNewAddress->value)->where('subject', $key->public_id.' '.$address)->sum('count');
    }

    /**
     * Run the purge and the alert now, in the order the schedule runs them in one tick.
     */
    private function runDailyJobs(): void
    {
        $jobs = [PurgeKeyAddresses::class => new PurgeKeyAddresses, RaiseUnusualKeyVolumes::class => new RaiseUnusualKeyVolumes];
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => array_key_exists((string) $event->description, $jobs)));
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->app->call([$jobs[(string) $event->description], 'handle']);
        }
    }

    /**
     * Run the alert's job now, with its settings as declared.
     */
    private function runVolumes(): void
    {
        $this->app->call([new RaiseUnusualKeyVolumes, 'handle']);
    }

    /**
     * The counts of the unusual-volume events of a key and a day.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<int>
     */
    private function volumeEvents(IntegrationKey $key, string $day): array
    {
        $counts = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::KeyUnusualVolume->value)->where('subject', $key->public_id.' '.$day)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }

    /**
     * The days a key has address rows for, in order, each followed by its address where it is not the
     * one {@see calls()} calls from unless told.
     *
     * @param  IntegrationKey  $key  The key.
     * @return list<string>
     */
    private function days(IntegrationKey $key): array
    {
        $rows = DB::table('key_addresses')->where('integration_key_id', $key->id)->orderBy('day')->orderBy('address')->get(['day', 'address']);

        return array_values(array_map(static fn (\stdClass $row): string => $row->address === '203.0.113.40' ? (string) $row->day : $row->day.' '.$row->address, $rows->all()));
    }
}
