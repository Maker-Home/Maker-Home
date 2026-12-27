<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\ActorContext;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupType;
use App\Enums\Scheduling\Schedule as ScheduleName;
use App\Jobs\Backups\RunBackup;
use App\Jobs\Backups\TestRestore;
use App\Jobs\Backups\WatchBackups;
use App\Models\People\Person;
use App\Models\Scheduling\ScheduledJob;
use App\Providers\BackupsServiceProvider;
use App\Services\Integrations\GuardedBackupDestinationPlugin;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\ActedBy;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\ApiTestCase;
use Tests\Support\Backups\SlowBackupDestination;
use Tests\Support\FakeActorContext;

/**
 * The backups' place in the system: the nightly backup and the hourly watch on the schedule, and the restore test
 * each good backup starts (OPS-3, OPS-30, OPS-34, OPS-35, OPS-36).
 */
final class BackupScheduleTest extends BackupsTestCase
{
    public function test_the_backup_and_the_watch_are_on_the_schedule_and_a_good_backup_starts_the_restore_test_of_itself(): void
    {
        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 1);
        $this->travelPastEveryRun();
        $events = $this->events();
        $expected = [RunBackup::key() => '0 0 * * *', WatchBackups::key() => '0 * * * *'];
        foreach ($expected as $key => $expression) {
            $this->assertInstanceOf(Event::class, $events[$key] ?? null, "{$key} is on the schedule.");
            $this->assertSame($expression, $events[$key]->expression);
            $this->assertFalse($events[$key]->withoutOverlapping, 'Backup work is kept apart by its own lock, which ends with its process.');
        }
        $before = (int) DB::table('backup_runs')->max('id');

        $events[RunBackup::key()]->run($this->app);
        $this->travel(2)->hours();
        $events[WatchBackups::key()]->run($this->app);

        $made = DB::table('backup_runs')->where('id', '>', $before)->orderBy('id')->get(['type', 'contents', 'outcome', 'destination', 'name'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([
            ['type' => 'backup', 'contents' => 'database', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['type' => 'backup', 'contents' => 'auditTrail', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['type' => 'backup', 'contents' => 'storedFiles', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['type' => 'restoreTest', 'contents' => 'database', 'outcome' => 'succeeded', 'destination' => $this->destination],
        ], array_map(static fn (array $row): array => array_diff_key($row, ['name' => true]), ApiTestCase::withoutTags($made)));
        $this->assertIsString($made[0]['name']);
        $this->assertSame($made[0]['name'], $made[3]['name'], 'The test is of the backup that started it.');
        $this->assertTrue($this->log->has('error', 'The last good backup is older than the setting allows'));
    }

    public function test_a_failed_backup_starts_no_restore_test(): void
    {
        $this->travelPastEveryRun();
        $this->settings->set(BackupSettings::DESTINATION, 'NoSuchDestination');
        $before = (int) DB::table('backup_runs')->max('id');

        $this->events()[RunBackup::key()]->run($this->app);

        $made = DB::table('backup_runs')->where('id', '>', $before)->orderBy('id')->get(['type', 'outcome'])->map(static fn (object $row): array => [$row->type, $row->outcome])->all();
        $this->assertSame([['backup', 'failed']], $made);
    }

    public function test_a_persons_scheduled_backup_and_restore_test_run_and_name_that_person(): void
    {
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $personId = $person->publicId();
        $this->travelPastEveryRun();
        $backupRow = $this->scheduledOnce(RunBackup::key(), $person);
        $testRow = $this->scheduledOnce(TestRestore::key(), $person);

        [$backupCode, $backupPrinted] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $backupRow->public_id]);
        [$testCode, $testPrinted] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $testRow->public_id]);

        $this->assertSame([0, 0], [$backupCode, $testCode], $backupPrinted.$testPrinted);
        $rows = DB::table('backup_runs')->where('for_person_id', $personId->value)->orderBy('id')->get(['type', 'outcome'])->map(static fn (object $row): array => [$row->type, $row->outcome])->all();
        $this->assertSame([['backup', 'succeeded'], ['backup', 'succeeded'], ['backup', 'succeeded'], ['restoreTest', 'succeeded'], ['restoreTest', 'succeeded']], $rows, 'The backup\'s own test and the scheduled one both name the person.');
    }

    public function test_storing_and_giving_back_are_held_to_the_backups_own_limit_and_every_other_call_to_the_ordinary_one(): void
    {
        $this->assertSame([30, 3600], [$this->settings->integer(IntegrationSettings::CALL_SECONDS), $this->settings->integer(BackupSettings::TRANSFER_SECONDS)]);
        $this->travelTo(now()->utc()->startOfSecond());
        $seconds = 120;
        $destination = new GuardedBackupDestinationPlugin($this->app->make(PluginGuard::class), $this->installed(), new SlowBackupDestination(function () use (&$seconds): void {
            $this->travel($seconds)->seconds();
        }));
        $file = sys_get_temp_dir().'/slow-'.bin2hex(random_bytes(6));
        file_put_contents($file, 'bytes');
        $backup = new BackupObject('database-slow.mhbk', BackupType::Database, $file, 5, hash('sha256', 'bytes'));

        $stored = $destination->write($backup);
        $this->assertInstanceOf(StoredBackup::class, $stored, 'A store of two minutes is answered, not refused as a call past its limit.');
        $givenBack = $destination->download($stored, $file);
        $selfTest = $destination->selfTest();
        $seconds = 3700;
        $tooSlow = $destination->write($backup);

        $this->assertTrue($givenBack);
        $this->assertInstanceOf(Refusal::class, $selfTest, 'Its own test is an ordinary call, held to the ordinary limit.');
        $this->assertInstanceOf(Refusal::class, $tooSlow, 'A store past the backups\' own limit is refused.');
    }

    public function test_outside_development_a_process_does_not_start_on_backup_keys_that_protect_nothing(): void
    {
        $plugin = new BackupsServiceProvider($this->app);
        config(['app.env' => 'production', 'backups.key' => null]);

        try {
            $plugin->refuseUnfitBackupKeys();
            $this->fail('A production process started without MH_BACKUP_KEY.');
        } catch (\RuntimeException $refused) {
            $this->assertStringStartsWith('MH_BACKUP_KEY is not set', $refused->getMessage());
        }
        config(['backups.key' => $this->keyText]);
        $plugin->refuseUnfitBackupKeys();

        $master = '1:'.bin2hex(random_bytes(32));
        $without = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'production', 'MH_ENCRYPTION_KEY' => $master, 'MH_BACKUP_KEY' => false])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);
        $withOwn = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'production', 'MH_ENCRYPTION_KEY' => $master, 'MH_BACKUP_KEY' => '1:'.bin2hex(random_bytes(32))])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);

        $this->assertNotSame(0, $without->exitCode());
        $this->assertStringContainsString('MH_BACKUP_KEY is not set', $without->output().$without->errorOutput());
        $this->assertSame(0, $withOwn->exitCode(), $withOwn->errorOutput());
    }

    /**
     * The schedule's events, by the name each runs under.
     *
     * @return array<string, Event>
     */
    private function events(): array
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $events[(string) $event->description] = $event;
        }

        return $events;
    }

    /**
     * A one-off row for a job, due now, scheduled by a person.
     *
     * @param  string  $job  The job's key.
     * @param  Person  $person  Who scheduled it.
     */
    private function scheduledOnce(string $job, Person $person): ScheduledJob
    {
        $row = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($person->public_id), fn (): ScheduledJob|Refusal => DB::transaction(fn (): ScheduledJob|Refusal => $this->app->make(ScheduledJobs::class)->schedule($job, ScheduleName::Once, now()->subMinute()->toDateTimeImmutable(), [], ActedBy::person($person))));
        $this->assertInstanceOf(ScheduledJob::class, $row);

        return $row;
    }

    /**
     * The test's destination plugin, as installed.
     */
    private function installed(): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $this->destination) {
                return $plugin;
            }
        }
        $this->fail('The test\'s destination is not installed.');
    }
}
