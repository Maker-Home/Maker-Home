<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\ActorContext;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupKind;
use App\Enums\Scheduling\Schedule as ScheduleName;
use App\Jobs\Backups\RunBackup;
use App\Jobs\Backups\TestRestore;
use App\Jobs\Backups\WatchBackups;
use App\Models\Scheduling\ScheduledJob;
use App\Providers\BackupsServiceProvider;
use App\Services\Integrations\GuardedBackupDestination;
use App\Services\Integrations\ProviderGuard;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\IntegrationSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\Backups\SlowBackupDestination;
use Tests\Support\FakeActorContext;

/**
 * The backups' place in the system (docs/design.md OPS-3, OPS-30, OPS-34, OPS-35, OPS-36, R83): the
 * nightly backup, the weekly restore test and the hourly watch are on the schedule and each does its
 * work when its event runs; the backup and the restore test run for a person's scheduled row and name
 * that person; storing and giving back a backup are held to the backups' own time limit and every other
 * call to the ordinary one; and a process outside development does not start on backup keys that
 * protect nothing.
 */
final class BackupScheduleTest extends BackupsTestCase
{
    public function test_the_three_jobs_are_on_the_schedule_and_each_does_its_work_when_its_event_runs(): void
    {
        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 1);
        $this->travelPastEveryRun();
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $events[(string) $event->description] = $event;
        }
        $expected = [RunBackup::key() => '0 0 * * *', TestRestore::key() => '0 6 * * 0', WatchBackups::key() => '0 * * * *'];
        foreach ($expected as $key => $expression) {
            $this->assertInstanceOf(Event::class, $events[$key] ?? null, "{$key} is on the schedule.");
            $this->assertSame($expression, $events[$key]->expression);
            $this->assertFalse($events[$key]->withoutOverlapping, 'Backup work is kept apart by its own lock, which ends with its process.');
        }
        $before = (int) DB::table('backup_runs')->max('id');

        $events[RunBackup::key()]->run($this->app);
        $events[TestRestore::key()]->run($this->app);
        $this->travel(2)->hours();
        $events[WatchBackups::key()]->run($this->app);

        $made = DB::table('backup_runs')->where('id', '>', $before)->orderBy('id')->get(['kind', 'contents', 'outcome', 'destination'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([
            ['kind' => 'backup', 'contents' => 'database', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['kind' => 'backup', 'contents' => 'auditTrail', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['kind' => 'backup', 'contents' => 'storedFiles', 'outcome' => 'succeeded', 'destination' => $this->destination],
            ['kind' => 'restoreTest', 'contents' => 'database', 'outcome' => 'succeeded', 'destination' => $this->destination],
        ], $made);
        $this->assertTrue($this->log->has('error', 'The last good backup is older than the setting allows'));
    }

    public function test_a_persons_scheduled_backup_and_restore_test_run_and_name_that_person(): void
    {
        $personId = $this->ids->next();
        $this->travelPastEveryRun();
        $backupRow = $this->scheduledOnce(RunBackup::key(), $personId);
        $testRow = $this->scheduledOnce(TestRestore::key(), $personId);

        [$backupCode, $backupPrinted] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $backupRow->public_id]);
        [$testCode, $testPrinted] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $testRow->public_id]);

        $this->assertSame([0, 0], [$backupCode, $testCode], $backupPrinted.$testPrinted);
        $rows = DB::table('backup_runs')->where('for_person_id', $personId->value)->orderBy('id')->get(['kind', 'outcome'])->map(static fn (object $row): array => [$row->kind, $row->outcome])->all();
        $this->assertSame([['backup', 'succeeded'], ['backup', 'succeeded'], ['backup', 'succeeded'], ['restoreTest', 'succeeded']], $rows);
    }

    public function test_storing_and_giving_back_are_held_to_the_backups_own_limit_and_every_other_call_to_the_ordinary_one(): void
    {
        $this->assertSame([30, 3600], [$this->settings->integer(IntegrationSettings::CALL_SECONDS), $this->settings->integer(BackupSettings::TRANSFER_SECONDS)]);
        $this->travelTo(now()->utc()->startOfSecond());
        $seconds = 120;
        $destination = new GuardedBackupDestination($this->app->make(ProviderGuard::class), $this->installed(), new SlowBackupDestination(function () use (&$seconds): void {
            $this->travel($seconds)->seconds();
        }));
        $file = sys_get_temp_dir().'/slow-'.bin2hex(random_bytes(6));
        file_put_contents($file, 'bytes');
        $backup = new BackupObject('database-slow.mhbk', BackupKind::Database, $file, 5, hash('sha256', 'bytes'));

        $stored = $destination->store($backup);
        $this->assertInstanceOf(StoredBackup::class, $stored, 'A store of two minutes is answered, not refused as a call past its limit.');
        $givenBack = $destination->giveBack($stored, $file);
        $selfTest = $destination->selfTest();
        $seconds = 3700;
        $tooSlow = $destination->store($backup);

        $this->assertTrue($givenBack);
        $this->assertInstanceOf(Refusal::class, $selfTest, 'Its own test is an ordinary call, held to the ordinary limit.');
        $this->assertInstanceOf(Refusal::class, $tooSlow, 'A store past the backups\' own limit is refused.');
    }

    public function test_outside_development_a_process_does_not_start_on_backup_keys_that_protect_nothing(): void
    {
        $provider = new BackupsServiceProvider($this->app);
        config(['app.env' => 'production', 'backups.key' => null]);

        try {
            $provider->refuseUnfitBackupKeys();
            $this->fail('A production process started without MH_BACKUP_KEY.');
        } catch (\RuntimeException $refused) {
            $this->assertStringStartsWith('MH_BACKUP_KEY is not set', $refused->getMessage());
        }
        config(['backups.key' => $this->keyText]);
        $provider->refuseUnfitBackupKeys();

        $master = '1:'.bin2hex(random_bytes(32));
        $without = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'production', 'MH_ENCRYPTION_KEY' => $master, 'MH_BACKUP_KEY' => false])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);
        $withOwn = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'production', 'MH_ENCRYPTION_KEY' => $master, 'MH_BACKUP_KEY' => '1:'.bin2hex(random_bytes(32))])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);

        $this->assertNotSame(0, $without->exitCode());
        $this->assertStringContainsString('MH_BACKUP_KEY is not set', $without->output().$without->errorOutput());
        $this->assertSame(0, $withOwn->exitCode(), $withOwn->errorOutput());
    }

    /**
     * A one-off row for a job, due now, scheduled by a person.
     *
     * @param  string  $job  The job's key.
     * @param  PublicId  $personId  Who scheduled it.
     */
    private function scheduledOnce(string $job, PublicId $personId): ScheduledJob
    {
        $row = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($personId->value), fn (): ScheduledJob|Refusal => DB::transaction(fn (): ScheduledJob|Refusal => $this->app->make(ScheduledJobs::class)->schedule($job, ScheduleName::Once, now()->subMinute()->toDateTimeImmutable(), [], $personId)));
        $this->assertInstanceOf(ScheduledJob::class, $row);

        return $row;
    }

    /**
     * The test's destination provider, as installed.
     */
    private function installed(): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $this->destination) {
                return $provider;
            }
        }
        $this->fail('The test\'s destination is not installed.');
    }
}
