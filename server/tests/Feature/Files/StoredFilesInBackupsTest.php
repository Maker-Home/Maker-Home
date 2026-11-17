<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\BackupType;
use App\Enums\Integrations\PluginState;
use App\Jobs\Files\RemoveKeptFile;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\BackupWork;
use App\Services\Backups\RestoreTester;
use App\Services\Database\MigrationCatalogue;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\EncryptedBackupFile;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Plugins\LocalDisk\LocalDiskStorage;
use Tests\Feature\Backups\BackupsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedRandomSource;

/**
 * The stored files go with every backup (docs/design.md OPS-3, OPS-30, OPS-35, SEC-17): a backup sends the
 * bytes of every file its database records, sealed with the backups' key, so neither a picture kept as it
 * is nor a paper kept encrypted can be read at the destination; the restore test proves the backup holds,
 * whole, every file the restored database records, and fails naming those it does not; a backup of the
 * files that could not read every file is a failure of the files alone, which never costs the night's
 * backup of the database and never rotates out the last whole one; after a lost disk a restore puts each
 * file back at the plugin its record names, what stands at a file's location in its place included, so it
 * opens as it was kept, and holds every record to its size and SHA-256; a restore is refused on a
 * database that is not the backup's; the restore test and putting files back each stop on a database
 * short of a migration this code has, saying an earlier version made it; and a removal waits while backup
 * work runs. Each test has a
 * database of its own, since several leave records whose bytes are gone.
 */
final class StoredFilesInBackupsTest extends BackupsTestCase
{
    /** The test's purpose kept as it is. */
    private const string PICTURES = 'backedUpPictures';

    /** The test's purpose kept encrypted. */
    private const string PAPERS = 'backedUpPapers';

    /** A PNG's first bytes. */
    private const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /** The folder the test's storage plugin keeps files in. */
    private string $files;

    /** The test's storage plugin. */
    private InstalledPlugin $storage;

    /**
     * Its tests leave records whose bytes are gone, so each has a database of its own.
     */
    #[\Override]
    protected static function databaseForEachTest(): bool
    {
        return true;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->declarePurposes();
        $this->files = $this->newFolder('files');
        $this->storage = $this->placeStorage($this->files);
        $this->settings->set(FilesSettings::PLUGIN, $this->storage->id->value);
    }

    /**
     * The test's purposes, on an application booted again, beside the rest of its world.
     */
    #[\Override]
    protected function bindWorld(): void
    {
        parent::bindWorld();
        $this->declarePurposes();
        foreach ([PluginRegistry::class, StoredFiles::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }

    public function test_a_backup_carries_every_stored_file_sealed_and_its_restore_test_proves_them_whole(): void
    {
        $person = $this->member();
        $picture = self::PNG.random_bytes(150_000);
        $paper = str_repeat("A signed paper, kept encrypted.\n", 2000);
        $this->keep(self::PICTURES, $person, $picture);
        $this->keep(self::PAPERS, $person, $paper);
        $this->travelPastEveryRun();

        $backup = $this->app->make(BackupMaker::class)->run();
        $kept = $this->storedFilesOf($backup);
        $test = $this->app->make(RestoreTester::class)->test((string) $backup->name);

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $this->assertSame([BackupRunType::Backup, BackupOutcome::Succeeded], [$kept->type, $kept->outcome], (string) $kept->detail);
        $this->assertStringStartsWith('storedFiles-', (string) $kept->name);
        $atDestination = (string) file_get_contents($this->folder.'/'.$kept->name);
        $this->assertStringStartsWith(EncryptedBackupFile::MAGIC, $atDestination);
        $this->assertStringNotContainsString(substr($picture, 20, 64), $atDestination, 'A file kept as it is is sealed with the backups\' key.');
        $this->assertStringNotContainsString('A signed paper', $atDestination);
        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertStringContainsString('The stored files created with it hold all 2 of the files it records whole.', (string) $test->detail);
        $this->assertSame((string) $kept->name, $this->app->make(BackupStatus::class)->now()->lastWholeStoredFiles?->name);
    }

    public function test_a_backup_whose_plugin_gives_no_file_fails_for_the_files_alone_and_never_rotates_out_the_last_whole_one(): void
    {
        $this->settings->set(BackupSettings::KEEP_COUNT, 2);
        $person = $this->member();
        $file = $this->keep(self::PICTURES, $person, self::PNG.random_bytes(2000));
        $this->travelPastEveryRun();
        $whole = $this->app->make(BackupMaker::class)->run();
        $wholeFiles = $this->storedFilesOf($whole);
        rename($this->files, $this->files.'-unfit');

        $nights = [];
        foreach (range(1, 4) as $night) {
            $this->travel(1)->days();
            $nights[] = $this->app->make(BackupMaker::class)->run();
        }
        [$statusCode, $statusPrinted] = $this->runCommand('mh:backup:status');
        $state = $this->app->make(BackupStatus::class)->now();

        foreach ($nights as $night) {
            $this->assertSame(BackupOutcome::Succeeded, $night->outcome, 'The database\'s backup is never given up for a file.');
            $files = $this->storedFilesOf($night);
            $this->assertSame(BackupOutcome::Failed, $files->outcome);
            $this->assertStringContainsString("1 of them could not be read whole and are not in it, so it is not a whole backup of the files: {$file->public_id} (".self::PICTURES.').', (string) $files->detail);
        }
        $this->assertTrue($this->log->has('error', 'Stored files are left out of a backup'));
        $this->assertFileExists($this->folder.'/'.$wholeFiles->name, 'The newest backup that holds every file whole is kept, however many nights pass.');
        $this->assertSame([(string) $nights[2]->name, (string) $nights[3]->name], array_values(array_filter($this->folderFiles(), static fn (string $name): bool => str_starts_with($name, 'database-') && str_ends_with($name, '.mhbk'))), 'The backups of the database rotate as the setting says.');
        $this->assertCount(3, array_filter($this->folderFiles(), static fn (string $name): bool => str_starts_with($name, 'storedFiles-') && str_ends_with($name, '.mhbk')), 'The whole one, and the newest two that are not whole.');
        $this->assertSame([$nights[3]->name, $wholeFiles->name], [$state->lastGoodBackup?->name, $state->lastWholeStoredFiles?->name]);
        $this->assertSame(0, $statusCode, $statusPrinted);
        $this->assertStringContainsString('Last backup of every stored file whole: '.$wholeFiles->finishedAt->format('Y-m-d H:i:s').' UTC: '.$wholeFiles->name, $statusPrinted);
    }

    public function test_a_backup_of_the_stored_files_the_destination_refuses_costs_the_database_nothing(): void
    {
        $this->keep(self::PICTURES, $this->member(), self::PNG.random_bytes(1000));
        $this->travelPastEveryRun();
        $random = new FixedRandomSource('refusedFiles'.bin2hex(random_bytes(4)));
        $batchBytes = random_bytes(16);
        $random->queue($batchBytes);
        $batch = PublicId::fromBits($batchBytes)->value;
        $stamp = CarbonImmutable::now()->utc()->format('Ymd\THis\Z');
        mkdir("{$this->folder}/storedFiles-{$stamp}-{$batch}.mhbk");
        $maker = $this->app->make(BackupMaker::class, ['ids' => new PublicIdGenerator($random)]);

        $backup = $maker->run();
        $files = $this->storedFilesOf($backup);

        $this->assertSame([BackupOutcome::Succeeded, $batch], [$backup->outcome, $backup->batch], (string) $backup->detail);
        $this->assertFileExists("{$this->folder}/database-{$stamp}-{$batch}.mhbk");
        $this->assertFileExists("{$this->folder}/auditTrail-{$stamp}-{$batch}.mhbk");
        $this->assertSame([BackupOutcome::Failed, ''], [$files->outcome, (string) $files->name]);
        $this->assertStringStartsWith("The destination {$this->destination} did not take the backup: ", (string) $files->detail);
        $this->assertTrue($this->log->has('error', 'A backup of the stored files failed'));
        $this->assertFalse($this->log->has('error', 'A backup failed'), 'The run did not fail.');
        $this->assertSame([], $this->temporaryBackupFiles());
        rmdir("{$this->folder}/storedFiles-{$stamp}-{$batch}.mhbk");
    }

    public function test_a_restore_test_fails_naming_each_file_the_backup_could_not_read_whole(): void
    {
        $person = $this->member();
        $picture = self::PNG.random_bytes(1000);
        $kept = [$this->keep(self::PICTURES, $person, $picture), $this->keep(self::PAPERS, $person, 'A paper the backup could not read.'), $this->keep(self::PICTURES, $person, self::PNG.random_bytes(800))];
        $this->travelPastEveryRun();
        rename($this->files.'/'.$kept[0]->location, $this->files.'/'.$kept[0]->location.'-aside');
        $changed = (string) file_get_contents($this->files.'/'.$kept[1]->location);
        file_put_contents($this->files.'/'.$kept[1]->location, strrev($changed));
        $backup = $this->app->make(BackupMaker::class)->run();
        rename($this->files.'/'.$kept[0]->location.'-aside', $this->files.'/'.$kept[0]->location);
        file_put_contents($this->files.'/'.$kept[1]->location, $changed);

        $test = $this->app->make(RestoreTester::class)->test((string) $backup->name);

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome);
        $this->assertSame(BackupOutcome::Failed, $this->storedFilesOf($backup)->outcome);
        $this->assertSame(BackupOutcome::Failed, $test->outcome, 'A backup that holds none of a file\'s bytes is no tested restore.');
        $this->assertStringContainsString("2 stored files the restored database records are not in the backup whole: {$kept[0]->public_id} (".self::PICTURES."), not given by its plugin when it was created, {$kept[1]->public_id} (".self::PAPERS.'), not as recorded when it was created.', (string) $test->detail);
        $this->assertStringNotContainsString($kept[2]->public_id, (string) $test->detail);
    }

    public function test_after_a_lost_disk_a_restore_puts_each_file_back_where_its_record_says_and_it_opens_as_kept(): void
    {
        $person = $this->member();
        $picture = self::PNG.random_bytes(90_000);
        $paper = str_repeat("Another paper.\n", 3000);
        $kept = [$this->keep(self::PICTURES, $person, $picture), $this->keep(self::PAPERS, $person, $paper)];
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        foreach ($kept as $file) {
            unlink($this->files.'/'.$file->location);
        }
        $lost = $this->app->make(StoredFiles::class)->open(self::PICTURES, $person, $kept[0]->public_id);

        $told = [];
        $run = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored) use (&$told): void {
            $told[] = $stored->name;
        });
        $again = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored): void {});

        $this->assertInstanceOf(Refusal::class, $lost, 'With its bytes gone the file does not open.');
        $this->assertSame([BackupRunType::Restore, BackupType::StoredFiles, BackupOutcome::Succeeded], [$run->type, $run->contents, $run->outcome], (string) $run->detail);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('2 stored files were put back', (string) $run->detail);
        $this->assertStringContainsString('0 stored files were put back, 2 were held whole already', (string) $again->detail, 'It can be run again, and puts back nothing held.');
        $this->assertSame(BackupOutcome::Succeeded, $again->outcome);
        $this->assertOpensAs($person, $kept[0], self::PICTURES, $picture);
        $this->assertOpensAs($person, $kept[1], self::PAPERS, $paper);
    }

    public function test_a_file_cut_short_at_its_location_is_not_taken_for_it_and_is_put_back_from_the_backup(): void
    {
        $person = $this->member();
        $picture = self::PNG.random_bytes(40_000);
        $file = $this->keep(self::PICTURES, $person, $picture);
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        file_put_contents($this->files.'/'.$file->location, substr($picture, 0, 100));

        $run = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored): void {});

        $this->assertSame(BackupOutcome::Succeeded, $run->outcome, (string) $run->detail);
        $this->assertStringContainsString('1 stored files were put back, 0 were held whole already', (string) $run->detail);
        $this->assertOpensAs($person, $file, self::PICTURES, $picture);
    }

    public function test_putting_back_names_every_file_its_plugin_does_not_hold_whole_by_its_id_and_purpose(): void
    {
        $person = $this->member();
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $after = [];
        foreach (range(1, 7) as $one) {
            $after[] = $this->keep($one % 2 === 0 ? self::PAPERS : self::PICTURES, $person, $one % 2 === 0 ? "Paper {$one}." : self::PNG.random_bytes(500));
        }
        foreach ($after as $file) {
            unlink($this->files.'/'.$file->location);
        }

        [$code, $printed] = $this->runCommand('mh:backup:restore-files', ['name' => $backup->name, '--for' => $this->ids->next()->value]);
        $run = DB::table('backup_runs')->where('type', BackupRunType::Restore->value)->orderByDesc('id')->first(['outcome', 'detail']);

        $this->assertSame(1, $code, $printed);
        $this->assertNotNull($run);
        $this->assertSame(BackupOutcome::Failed->value, $run->outcome);
        $newest = array_reverse($after);
        $this->assertStringContainsString('7 files the database records are not held whole by their plugin: '.implode(', ', array_map(static fn (StoredFile $file): string => "{$file->public_id} ({$file->purpose})", array_slice($newest, 0, 5))).' and 2 more.', (string) $run->detail, 'The row keeps the count and the first five, the newest first.');
        foreach ($newest as $file) {
            $this->assertStringContainsString("  {$file->public_id} ({$file->purpose})\n", $printed, 'The terminal is told every one.');
        }
    }

    public function test_putting_files_back_is_refused_on_a_database_that_neither_made_the_backup_nor_was_restored_from_it(): void
    {
        $person = $this->member();
        $file = $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $elsewhere = $this->asIfMadeElsewhere($backup);
        unlink($this->files.'/'.$file->location);

        $run = $this->app->make(BackupRestorer::class)->restoreFiles($elsewhere, null, static function (EncryptedBackupReader $reader, StoredBackup $stored): void {});

        $this->assertSame(BackupOutcome::Failed, $run->outcome);
        $this->assertSame("The database the server runs on was neither restored from the backup {$elsewhere} nor created it, so its records are not that backup's and nothing was put back. Move the server to the database the backup was restored into, then run this again.", $run->detail);
        $this->assertFileDoesNotExist($this->files.'/'.$file->location, 'Nothing was put back.');
    }

    public function test_a_restore_test_of_a_database_short_of_a_migration_stops_and_says_an_earlier_version_made_it(): void
    {
        $person = $this->member();
        $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        $last = $this->shortOfTheLastMigration();
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();

        $test = $this->app->make(RestoreTester::class)->test((string) $backup->name);

        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        $this->assertSame(BackupOutcome::Failed, $test->outcome);
        $this->assertSame("The restored database lacks 1 of the migrations this version of the code has, the first of them {$last}, so the backup was created by an earlier version and nothing in it was read. A backup is restored and tested with the version that created it.", $test->detail);
        $this->assertSame([], $this->scratchDatabases(), 'The scratch database is dropped.');
    }

    public function test_putting_files_back_on_a_database_short_of_a_migration_stops_and_says_an_earlier_version_made_it(): void
    {
        $person = $this->member();
        $file = $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        unlink($this->files.'/'.$file->location);
        $last = $this->shortOfTheLastMigration();
        $told = false;

        $run = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored) use (&$told): void {
            $told = true;
        });

        $this->assertSame(BackupOutcome::Failed, $run->outcome);
        $this->assertSame("The database the server runs on lacks 1 of the migrations this version of the code has, the first of them {$last}, so this version does not read its records and nothing was put back. A backup created by an earlier version is restored, and its stored files put back, with that version.", $run->detail);
        $this->assertFalse($told, 'It stopped before the backup was opened.');
        $this->assertFileDoesNotExist($this->files.'/'.$file->location, 'Nothing was put back.');
    }

    public function test_a_backup_restored_into_a_new_database_puts_back_every_file_once_the_server_runs_on_it(): void
    {
        $commit = bin2hex(random_bytes(20));
        $this->useCheckout($commit);
        $person = $this->member();
        $picture = self::PNG.random_bytes(30_000);
        $paper = str_repeat("A paper of the lost disk.\n", 400);
        $kept = [$this->keep(self::PICTURES, $person, $picture), $this->keep(self::PAPERS, $person, $paper)];
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);
        foreach ($kept as $file) {
            unlink($this->files.'/'.$file->location);
        }
        $into = $this->emptyDatabase();
        $forPerson = $this->ids->next()->value;

        [$restoreCode, $restorePrinted] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--into' => $into, '--for' => $forPerson]);
        $this->moveServerTo($into);
        [$filesCode, $filesPrinted] = $this->runCommand('mh:backup:restore-files', ['name' => $backup->name, '--for' => $forPerson]);

        $this->assertSame(0, $restoreCode, $restorePrinted);
        $this->assertStringContainsString("It was created by the code at commit {$commit}: check that version out, or run ./mh db status and apply what is pending, before anything else starts.", $restorePrinted);
        $this->assertSame(0, $filesCode, $filesPrinted);
        $this->assertStringContainsString("It was created by the code at commit {$commit}", $filesPrinted);
        $this->assertStringContainsString('2 stored files were put back, 0 were held whole already, 0 the database no longer records were left, and 0 were not in the backup whole. Every file the database records is held whole by its plugin.', $filesPrinted);
        $restored = $person->fresh();
        $this->assertInstanceOf(Person::class, $restored, 'The person is read from the restored database.');
        $this->assertOpensAs($restored, $kept[0], self::PICTURES, $picture);
        $this->assertOpensAs($restored, $kept[1], self::PAPERS, $paper);
    }

    public function test_a_file_removed_while_backup_work_runs_keeps_its_bytes_until_the_work_ends(): void
    {
        $person = $this->member();
        $file = $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        $queue = 'heldRemovals'.$this->ids->next()->value;
        $job = (new RemoveKeptFile($file->plugin_id, $file->location, $file->kept_size_bytes, $file->kept_sha256))->onQueue($queue);
        $work = $this->app->make(BackupWork::class);
        $jobs = $this->app->make(Dispatcher::class);
        $this->travelTo(CarbonImmutable::now()->startOfSecond());

        $this->assertTrue($work->begin());
        try {
            $job->handle($this->app->make(StoredFiles::class), $work, $jobs);
        } finally {
            $work->end();
        }
        $held = is_file($this->files.'/'.$file->location);
        $pushed = DB::table('jobs')->where('queue', $queue)->get(['payload', 'attempts', 'available_at']);
        $job->handle($this->app->make(StoredFiles::class), $work, $jobs);

        $this->assertTrue($held, 'While backup work runs, the bytes stay.');
        $this->assertCount(1, $pushed, 'It is pushed again for later.');
        $again = $pushed->first();
        $this->assertNotNull($again);
        $this->assertSame(0, (int) $again->attempts, 'Being held back costs no try.');
        $this->assertSame(CarbonImmutable::now()->getTimestamp() + RemoveKeptFile::HELD_SECONDS, (int) $again->available_at);
        $this->assertStringContainsString('RemoveKeptFile', (string) $again->payload);
        $this->assertFileDoesNotExist($this->files.'/'.$file->location, 'Once the work has ended, it is removed.');
    }

    /**
     * Make the test's own database one that an earlier version made, short of the last migration this
     * code has, as Laravel's record of migrations says, and name that migration.
     */
    private function shortOfTheLastMigration(): string
    {
        $names = array_keys($this->app->make(MigrationCatalogue::class)->files());
        $last = (string) end($names);
        $this->assertSame(1, DB::table('migrations')->where('migration', $last)->delete(), 'The test\'s own database had applied it.');

        return $last;
    }

    /**
     * The row of the stored files a backup run made.
     *
     * @param  BackupRunRecord  $backup  The run's row for the database.
     */
    private function storedFilesOf(BackupRunRecord $backup): BackupRunRecord
    {
        $row = DB::table('backup_runs')->where('batch', $backup->batch)->where('type', BackupRunType::Backup->value)->where('contents', BackupType::StoredFiles->value)->first(['type', 'outcome', 'name', 'detail', 'finished_at']);
        $this->assertNotNull($row, 'The run made a backup of the stored files.');

        return new BackupRunRecord($backup->batch, BackupRunType::from((string) $row->type), BackupType::StoredFiles, BackupOutcome::from((string) $row->outcome), $backup->startedAt, CarbonImmutable::parse((string) $row->finished_at)->utc()->toDateTimeImmutable(), name: $row->name === null ? null : (string) $row->name, detail: (string) $row->detail);
    }

    /**
     * Keep a file for a person in a transaction of its own, as an operation would.
     *
     * @param  string  $purpose  What it is for.
     * @param  Person  $owner  Whose it is.
     * @param  string  $bytes  What it holds.
     */
    private function keep(string $purpose, Person $owner, string $bytes): StoredFile
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);
        $stream->rewind();
        $files = $this->app->make(StoredFiles::class);
        $file = $this->acting(static fn (): mixed => DB::transaction(static fn (): mixed => $files->keep($purpose, $owner, $stream)));
        $this->assertInstanceOf(StoredFile::class, $file);

        return $file;
    }

    /**
     * Install a copy of the local disk plugin under a name of its own beside the test's destination,
     * writing to a folder, and turn it on as an admin would.
     *
     * @param  string  $folder  Its folder setting.
     */
    private function placeStorage(string $folder): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($this->pluginRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->pluginRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        foreach ([PluginRegistry::class, StoredFiles::class, BackupMaker::class, RestoreTester::class, BackupRestorer::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $administration = $this->app->make(PluginAdministration::class);

        return $this->acting(fn (): InstalledPlugin => DB::transaction(function () use ($administration, $name, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($this->installed($name), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($this->installed($name), PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
    }

    /**
     * Assert that a file opens for its owner with the bytes it was kept with.
     *
     * @param  Person  $owner  Whose it is.
     * @param  StoredFile  $file  The file.
     * @param  string  $purpose  What it is for.
     * @param  string  $bytes  What it was kept with.
     */
    private function assertOpensAs(Person $owner, StoredFile $file, string $purpose, string $bytes): void
    {
        $opened = $this->app->make(StoredFiles::class)->open($purpose, $owner, $file->public_id);
        $this->assertInstanceOf(OpenedFile::class, $opened);
        $this->assertSame($bytes, $opened->contents());
    }

    /**
     * The backup of the database and of the stored files a run made, copied at the destination under a
     * batch this database knows nothing of, as a lost host's backups are found on its drive.
     *
     * @param  BackupRunRecord  $backup  The run's row for the database.
     * @return string The copy of the database's backup, by its name.
     */
    private function asIfMadeElsewhere(BackupRunRecord $backup): string
    {
        $other = $this->ids->next()->value;
        $names = [];
        foreach ([(string) $backup->name, (string) $this->storedFilesOf($backup)->name] as $name) {
            $copy = str_replace('-'.$backup->batch.'.', '-'.$other.'.', $name);
            copy($this->folder.'/'.$name, $this->folder.'/'.$copy);
            $meta = json_decode((string) file_get_contents($this->folder.'/'.$name.'.meta.json'), true, 4, JSON_THROW_ON_ERROR);
            $this->assertIsArray($meta);
            file_put_contents($this->folder.'/'.$copy.'.meta.json', json_encode([...$meta, 'name' => $copy], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $names[] = $copy;
        }

        return $names[0];
    }

    /**
     * Declare the test's purposes, one kept as it is and one kept encrypted.
     */
    private function declarePurposes(): void
    {
        $purposes = $this->app->make(FilePurposes::class);
        $purposes->declare(new FilePurpose(self::PICTURES, Person::class, [StoredFileType::Png], 1_000_000, false));
        $purposes->declare(new FilePurpose(self::PAPERS, Person::class, [StoredFileType::Text], 1_000_000, true));
    }

    /**
     * A person, made as an admin would make one.
     */
    private function member(): Person
    {
        $people = $this->app->make(PersonFixture::class);

        return $this->acting(static fn (): Person => $people->person());
    }

    /**
     * Do some work as a person acting.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function acting(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }

    /**
     * An installed plugin, by name.
     *
     * @param  string  $name  Its name.
     */
    private function installed(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }
}
