<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\BackupKind;
use App\Enums\Integrations\ProviderState;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\RestoreTester;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\EncryptedBackupFile;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Providers\LocalDisk\LocalDiskStorage;
use Tests\Feature\Backups\BackupsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The stored files go with every backup (docs/design.md OPS-3, OPS-30, OPS-35, SEC-17): a backup sends the
 * bytes of every file its database records, sealed with the backups' key, so neither a picture kept as it
 * is nor a paper kept encrypted can be read at the destination; the restore test proves the backup holds,
 * whole, every file the restored database records; and after a lost disk a restore puts each file back at
 * the provider its record names, so it opens as it was kept, and says of every record whether its file is
 * held. A restore test fails when the stored files made with the backup are gone.
 */
final class StoredFilesInBackupsTest extends BackupsTestCase
{
    /** The test's purpose kept as it is. */
    private const string PICTURES = 'backedUpPictures';

    /** The test's purpose kept encrypted. */
    private const string PAPERS = 'backedUpPapers';

    /** A PNG's first bytes. */
    private const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /** The folder the test's storage provider keeps files in. */
    private string $files;

    /** The test's storage provider. */
    private InstalledProvider $storage;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $purposes = $this->app->make(FilePurposes::class);
        $purposes->declare(new FilePurpose(self::PICTURES, Person::class, [StoredFileType::Png], 1_000_000, false));
        $purposes->declare(new FilePurpose(self::PAPERS, Person::class, [StoredFileType::Text], 1_000_000, true));
        $this->files = $this->newFolder('files');
        $this->storage = $this->placeStorage($this->files);
        $this->settings->set(FilesSettings::PROVIDER, $this->storage->id->value);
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
        $this->assertSame([BackupRunKind::Backup, BackupOutcome::Succeeded], [$kept->kind, $kept->outcome]);
        $this->assertStringStartsWith('storedFiles-', (string) $kept->name);
        $atDestination = (string) file_get_contents($this->folder.'/'.$kept->name);
        $this->assertStringStartsWith(EncryptedBackupFile::MAGIC, $atDestination);
        $this->assertStringNotContainsString(substr($picture, 20, 64), $atDestination, 'A file kept as it is is sealed with the backups\' key.');
        $this->assertStringNotContainsString('A signed paper', $atDestination);
        $this->assertSame(BackupOutcome::Succeeded, $test->outcome, (string) $test->detail);
        $this->assertStringContainsString('The stored files made with it hold 2 of the files it records whole', (string) $test->detail, 'The files of every other provider are not installed here, so they are counted as not read.');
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
        $this->assertSame([BackupRunKind::Restore, BackupKind::StoredFiles], [$run->kind, $run->contents]);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('2 stored files were put back', (string) $run->detail);
        $this->assertStringContainsString('0 stored files were put back, 2 were held already', (string) $again->detail, 'It can be run again, and puts back nothing held.');
        $this->assertStringNotContainsString($kept[0]->location, (string) $run->detail, 'A file put back is not named as missing.');
        $files = $this->app->make(StoredFiles::class);
        $picture = $files->open(self::PICTURES, $person, $kept[0]->public_id);
        $opened = $files->open(self::PAPERS, $person, $kept[1]->public_id);
        $this->assertInstanceOf(OpenedFile::class, $picture);
        $this->assertSame(self::PNG, substr($picture->contents(), 0, strlen(self::PNG)));
        $this->assertInstanceOf(OpenedFile::class, $opened);
        $this->assertSame($paper, $opened->contents());
    }

    public function test_a_restore_names_and_fails_on_a_file_its_record_names_and_no_provider_holds(): void
    {
        $person = $this->member();
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $after = $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        unlink($this->files.'/'.$after->location);

        $run = $this->app->make(BackupRestorer::class)->restoreFiles((string) $backup->name, null, static function (EncryptedBackupReader $reader, StoredBackup $stored): void {});

        $this->assertSame(BackupOutcome::Failed, $run->outcome);
        $this->assertStringContainsString('files the database records are not held by their provider', (string) $run->detail);
        $this->assertStringContainsString('provider: '.$after->location, (string) $run->detail, 'The newest such record is named first.');
    }

    public function test_a_restore_test_fails_when_the_stored_files_made_with_the_backup_are_gone(): void
    {
        $person = $this->member();
        $this->keep(self::PICTURES, $person, self::PNG.random_bytes(1000));
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        unlink($this->folder.'/'.$this->storedFilesOf($backup)->name);

        $test = $this->app->make(RestoreTester::class)->test((string) $backup->name);

        $this->assertSame(BackupOutcome::Failed, $test->outcome);
        $this->assertStringContainsString('did not give the backup storedFiles-', (string) $test->detail);
    }

    /**
     * The row of the stored files a backup run made.
     *
     * @param  BackupRunRecord  $backup  The run's row for the database.
     */
    private function storedFilesOf(BackupRunRecord $backup): BackupRunRecord
    {
        $row = DB::table('backup_runs')->where('batch', $backup->batch)->where('contents', BackupKind::StoredFiles->value)->first(['kind', 'outcome', 'name']);
        $this->assertNotNull($row, 'The run made a backup of the stored files.');

        return new BackupRunRecord($backup->batch, BackupRunKind::from((string) $row->kind), BackupKind::StoredFiles, BackupOutcome::from((string) $row->outcome), $backup->startedAt, $backup->finishedAt, name: (string) $row->name);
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
     * Install a copy of the local disk provider under a name of its own beside the test's destination,
     * writing to a folder, and turn it on as an admin would.
     *
     * @param  string  $folder  Its folder setting.
     */
    private function placeStorage(string $folder): InstalledProvider
    {
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($this->providerRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('providers/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->providerRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->providerRoot], $this->log));
        foreach ([ProviderRegistry::class, StoredFiles::class, BackupMaker::class, RestoreTester::class, BackupRestorer::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->acting(fn (): InstalledProvider => DB::transaction(function () use ($administration, $name, $folder): InstalledProvider {
            $changed = $administration->changeSettings($this->installed($name), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledProvider::class, $changed);
            $changed = $administration->changeState($this->installed($name), ProviderState::InUse);
            $this->assertInstanceOf(InstalledProvider::class, $changed);

            return $changed;
        }));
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
     * An installed provider, by name.
     *
     * @param  string  $name  Its name.
     */
    private function installed(string $name): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }
        $this->fail("No provider {$name} is installed.");
    }
}
