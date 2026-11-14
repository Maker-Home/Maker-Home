<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Jobs\IntegrationKeys\PurgeKeyAddresses;
use App\Jobs\IntegrationKeys\RaiseUnusualKeyVolumes;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * The daily counts of each key's calls, read and kept (docs/design.md SEC-28, PRM-12, D154): a key whose
 * calls on the day just ended pass the factor times its own recent days counts a security event of its
 * own kind, once for that key and day however often the job runs; a key with too few days of history,
 * and a day within the factor, raise nothing; and the rows older than the setting keeps them are purged,
 * a second purge removing nothing more. Both jobs are scheduled daily by the part's service provider.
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

    public function test_address_rows_older_than_the_setting_are_purged_and_a_second_purge_removes_nothing(): void
    {
        $today = now()->utc()->startOfDay();
        $this->travelTo($today->copy()->subDays(IntegrationKeySettings::DEFAULT_ADDRESS_KEEP_DAYS + 5));
        $key = $this->key();
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays(IntegrationKeySettings::DEFAULT_ADDRESS_KEEP_DAYS));
        $this->calls($key, 1);
        $this->travelTo($today->copy()->subDays(3));
        $this->calls($key, 1);

        $this->travelTo($today->copy()->addHours(1));
        $this->app->call([new PurgeKeyAddresses, 'handle']);
        $kept = $this->days($key);
        $this->app->call([new PurgeKeyAddresses, 'handle']);

        $this->assertSame([
            $today->copy()->subDays(IntegrationKeySettings::DEFAULT_ADDRESS_KEEP_DAYS)->format('Y-m-d'),
            $today->copy()->subDays(3)->format('Y-m-d'),
        ], $kept);
        $this->assertSame($kept, $this->days($key));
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
        return $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView], null, null, $this->ids->next())->key;
    }

    /**
     * Count calls of a key now, from one address.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  int  $calls  How many.
     */
    private function calls(IntegrationKey $key, int $calls): void
    {
        $addresses = $this->app->make(KeyAddresses::class);
        for ($i = 0; $i < $calls; $i++) {
            $addresses->count($key, '203.0.113.40');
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
            ->where('kind', SecurityEventKind::KeyUnusualVolume->value)->where('subject', $key->public_id.' '.$day)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }

    /**
     * The days a key has address rows for, in order.
     *
     * @param  IntegrationKey  $key  The key.
     * @return list<string>
     */
    private function days(IntegrationKey $key): array
    {
        return array_values(array_map(strval(...), DB::table('key_addresses')->where('integration_key_id', $key->id)->orderBy('day')->pluck('day')->all()));
    }
}
