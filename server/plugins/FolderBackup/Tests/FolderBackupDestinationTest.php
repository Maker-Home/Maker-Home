<?php

declare(strict_types=1);

namespace Plugins\FolderBackup\Tests;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\BackupDestinationAbility;
use App\Enums\Integrations\BackupType;
use App\Support\Backups\ApplicationFolders;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Plugins\FolderBackup\FolderBackupDestination;
use Tests\Support\Integrations\Conformance\BackupDestinationInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;

/**
 * The folder destination passes the `backupDestinationInterface` conformance suite with the abilities its
 * manifest declares, writes only to a fit folder that holds the operator's marker and stands outside the
 * application's own folders, leaves no copy cut short, nothing of a killed store and no backup unlisted,
 * and prunes the folder by its three settings after each store (OPS-3, OPS-34).
 */
final class FolderBackupDestinationTest extends BackupDestinationInterfaceConformance
{
    /** The folder the destination under test writes to. */
    private string $folder;

    /** A folder standing for the application's own. */
    private string $application;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->makeFolder('folderBackup');
        $this->application = $this->makeFolder('application');
    }

    /**
     * A destination writing to the test's own folder, holding nothing yet.
     */
    #[\Override]
    protected function destination(): BackupDestinationInterface
    {
        return $this->destinationWriting($this->folder);
    }

    /**
     * The abilities the plugin's manifest declares.
     *
     * @return list<BackupDestinationAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'FolderBackup');
        $declared = [];
        foreach (BackupDestinationAbility::cases() as $ability) {
            if ($manifest->declares($ability)) {
                $declared[] = $ability;
            }
        }

        return $declared;
    }

    public function test_the_manifest_names_this_class_and_declares_every_ability_it_has(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'FolderBackup');

        $this->assertSame(FolderBackupDestination::class, $manifest->class);
        $this->assertSame([BackupDestinationAbility::Downloads, BackupDestinationAbility::Lists, BackupDestinationAbility::Removes], $this->abilities());
        $this->assertNotNull($manifest->setting(FolderBackupDestination::FOLDER_SETTING));
        foreach ([FolderBackupDestination::KEEP_DAILY_SETTING, FolderBackupDestination::KEEP_WEEKLY_SETTING, FolderBackupDestination::KEEP_MONTHLY_SETTING] as $keep) {
            $this->assertNotNull($manifest->setting($keep), "The manifest declares {$keep}.");
        }
    }

    public function test_a_backup_is_kept_under_its_name_beside_its_description_and_listed_newest_first(): void
    {
        $now = new \DateTimeImmutable;
        $older = $this->destinationWriting($this->folder, new StoppedClock($now->modify('-2 days')))->write($this->backup('older', 'first'));
        $destination = $this->destinationWriting($this->folder, new StoppedClock($now->modify('-1 day')));
        $newer = $destination->write($this->backup('newer', 'second'));

        $this->assertInstanceOf(StoredBackup::class, $older);
        $this->assertInstanceOf(StoredBackup::class, $newer);
        $this->assertSame($this->folder.'/'.$newer->name, $newer->location);
        $this->assertFileExists($newer->location.'.meta.json');
        $listed = $destination->list();
        $this->assertIsArray($listed);
        $this->assertSame([$newer->name, $older->name], array_map(static fn (StoredBackup $one): string => $one->name, $listed));
        $this->assertSame([], glob($this->folder.'/.*.partial') ?: [], 'No copy in progress is left behind.');
    }

    public function test_a_store_prunes_the_folder_by_its_settings_and_keeps_the_newest_and_the_newest_whole(): void
    {
        $noon = (new \DateTimeImmutable('today noon'));
        $settings = [FolderBackupDestination::KEEP_DAILY_SETTING => 1, FolderBackupDestination::KEEP_WEEKLY_SETTING => 0, FolderBackupDestination::KEEP_MONTHLY_SETTING => 0];
        $names = [];
        foreach ([[3, 'database', true], [3, 'storedFiles', true], [2, 'database', true], [2, 'storedFiles', false], [1, 'database', true], [1, 'storedFiles', false]] as [$daysAgo, $type, $whole]) {
            $stored = $this->destinationWriting($this->folder, new StoppedClock($noon->modify("-{$daysAgo} days")), $settings)->write($this->backup("{$type}{$daysAgo}", "bytes {$type} {$daysAgo}", BackupType::from($type), $whole));
            $this->assertInstanceOf(StoredBackup::class, $stored);
            $names[] = $stored->name;
        }
        [$database3, $files3, , $files2, $database1, $files1] = $names;

        $listed = $this->destination()->list();

        $this->assertIsArray($listed);
        $this->assertEqualsCanonicalizing([$database1, $files1, $files2, $files3], array_map(static fn (StoredBackup $one): string => $one->name, $listed), 'The newest database stays alone; the newest whole backup of the files stays, with each newer one that is not whole.');
        $this->assertFileDoesNotExist($this->folder.'/'.$database3.'.meta.json', 'A backup removed goes with its description.');
    }

    public function test_the_manifest_defaults_hold_where_its_settings_are_empty(): void
    {
        $defaults = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'FolderBackup')->defaults();
        $this->assertSame([FolderBackupDestination::KEEP_DAILY_SETTING => 7, FolderBackupDestination::KEEP_WEEKLY_SETTING => 12, FolderBackupDestination::KEEP_MONTHLY_SETTING => 6], $defaults);
        $noon = (new \DateTimeImmutable('today noon'));
        $settings = [FolderBackupDestination::KEEP_WEEKLY_SETTING => 0, FolderBackupDestination::KEEP_MONTHLY_SETTING => 0];
        foreach (range(8, 0) as $daysAgo) {
            $this->assertInstanceOf(StoredBackup::class, $this->destinationWriting($this->folder, new StoppedClock($noon->modify("-{$daysAgo} days")), $settings)->write($this->backup("day{$daysAgo}", "bytes {$daysAgo}")));
        }

        $listed = $this->destination()->list();

        $this->assertIsArray($listed);
        $this->assertCount(7, $listed, 'A week of days with the setting empty.');
    }

    public function test_whether_a_backup_is_whole_is_kept_in_its_description(): void
    {
        $destination = $this->destinationWriting($this->folder, new StoppedClock(new \DateTimeImmutable));
        $stored = $destination->write($this->backup('partial', 'bytes', BackupType::StoredFiles, false));
        $this->assertInstanceOf(StoredBackup::class, $stored);

        $listed = $destination->list();
        $description = (array) json_decode((string) file_get_contents($stored->location.'.meta.json'), true);
        unset($description['whole']);
        file_put_contents($stored->location.'.meta.json', json_encode($description));
        $relisted = $destination->list();

        $this->assertIsArray($listed);
        $this->assertSame([false], array_map(static fn (StoredBackup $one): bool => $one->whole, $listed));
        $this->assertIsArray($relisted);
        $this->assertSame([true], array_map(static fn (StoredBackup $one): bool => $one->whole, $relisted), 'A description without it reads as whole.');
    }

    public function test_a_description_written_when_the_type_was_called_kind_still_reads(): void
    {
        $destination = $this->destinationWriting($this->folder, new StoppedClock(new \DateTimeImmutable));
        $stored = $destination->write($this->backup('earlier', 'bytes'));
        $this->assertInstanceOf(StoredBackup::class, $stored);
        $description = (array) json_decode((string) file_get_contents($stored->location.'.meta.json'), true);
        $this->assertArrayHasKey('type', $description, 'A description is written under the name type.');
        $description['kind'] = $description['type'];
        unset($description['type']);
        file_put_contents($stored->location.'.meta.json', json_encode($description));

        $listed = $destination->list();
        $this->assertIsArray($listed);
        $this->assertSame([[$stored->name, $stored->type]], array_map(static fn (StoredBackup $one): array => [$one->name, $one->type], $listed));
    }

    public function test_a_folder_inside_the_applications_own_is_refused_and_nothing_is_written(): void
    {
        $inside = $this->application.'/backups';
        mkdir($inside);
        touch($inside.'/'.FolderBackupDestination::MARKER);
        $destination = $this->destinationWriting($inside);

        $stored = $destination->write($this->backup('refused', 'bytes'));
        $test = $destination->selfTest();

        $this->assertInstanceOf(Refusal::class, $stored);
        $this->assertSame(RefusalCode::Unavailable, $stored->code);
        $this->assertStringContainsString("inside the application's own folder", $stored->message);
        $this->assertFalse($test->passed);
        $this->assertSame([], $this->contents($inside));
    }

    public function test_a_link_into_the_applications_folder_is_inside_it_too(): void
    {
        $link = $this->makeFolder('linkHolder').'/toApplication';
        symlink($this->application, $link);

        $this->assertInstanceOf(Refusal::class, $this->destinationWriting($link)->write($this->backup('linked', 'bytes')));
    }

    public function test_a_folder_that_is_not_set_not_absolute_or_missing_is_refused_by_name(): void
    {
        $this->assertSame('No folder is set for backups.', $this->refusalOf(new FolderBackupDestination(new PluginContext('FolderBackup', new PluginSettings([]), new MemoryPluginStore), new ApplicationFolders([$this->application]), new StoppedClock(new \DateTimeImmutable))));
        $this->assertStringContainsString('is not an absolute path', $this->refusalOf($this->destinationWriting('relative/folder')));
        $this->assertStringContainsString('does not exist', $this->refusalOf($this->destinationWriting($this->folder.'/missing')));
    }

    public function test_its_own_test_passes_for_a_folder_it_can_write_and_leaves_nothing_there(): void
    {
        $outcome = $this->destinationWriting($this->folder)->selfTest();

        $this->assertTrue($outcome->passed);
        $this->assertSame([], $this->contents($this->folder));
    }

    public function test_a_folder_without_its_marker_is_refused_as_a_drive_that_may_not_be_mounted(): void
    {
        $unmounted = $this->makeFolder('mountPoint', false);
        $destination = $this->destinationWriting($unmounted);

        $stored = $destination->write($this->backup('unmounted', 'bytes'));
        $test = $destination->selfTest();

        $this->assertInstanceOf(Refusal::class, $stored);
        $this->assertSame("The backup folder {$unmounted} holds no marker file .mh-backup-folder: the drive may not be mounted. Once it is, the operator creates that file in the folder on the drive itself, once.", $stored->message);
        $this->assertFalse($test->passed);
        $this->assertSame($stored->message, $test->detail);
        $this->assertSame([], array_values(array_diff(scandir($unmounted) ?: [], ['.', '..'])));
    }

    public function test_the_copy_a_killed_store_left_is_removed_by_the_next_store(): void
    {
        file_put_contents($this->folder.'/.database-killed.mhbk.partial', 'half a backup');
        file_put_contents($this->folder.'/.database-killed.mhbk.meta.json.partial', '{"name"');

        $stored = $this->destination()->write($this->backup('next', 'bytes'));

        $this->assertInstanceOf(StoredBackup::class, $stored);
        $this->assertSame([], glob($this->folder.'/.*.partial') ?: []);
    }

    public function test_a_backup_whose_description_cannot_be_written_is_removed_again(): void
    {
        $backup = $this->backup('undescribed', 'bytes');
        mkdir($this->folder.'/'.$backup->name.'.meta.json');

        $stored = $this->destination()->write($backup);

        $this->assertInstanceOf(Refusal::class, $stored);
        $this->assertStringContainsString('could not be written', $stored->message);
        $this->assertFileDoesNotExist($this->folder.'/'.$backup->name);
        $this->assertSame([], glob($this->folder.'/.*.partial') ?: []);
    }

    public function test_a_copy_that_does_not_match_its_checksum_is_refused_and_not_kept(): void
    {
        $source = $this->file('the real bytes');
        $wrong = new BackupObject('mismatch-'.bin2hex(random_bytes(4)).'.mhbk', BackupType::Database, $source, 14, hash('sha256', 'other bytes'));

        $stored = $this->destination()->write($wrong);

        $this->assertInstanceOf(Refusal::class, $stored);
        $this->assertSame([], $this->contents($this->folder));
    }

    public function test_a_backup_it_no_longer_holds_is_not_found(): void
    {
        $destination = $this->destination();
        $stored = $destination->write($this->backup('gone', 'bytes'));
        $this->assertInstanceOf(StoredBackup::class, $stored);
        unlink($stored->location);

        $this->assertSame(RefusalCode::NotFound, $this->codeOf($destination->download($stored, $this->file(''))));
        $this->assertSame(RefusalCode::NotFound, $this->codeOf($destination->delete($stored)));
        $this->assertSame([], $destination->list());
    }

    /**
     * A destination writing to a folder, as the registry would make it, with its manifest's defaults.
     *
     * @param  string  $folder  The folder setting.
     * @param  ?StoppedClock  $clock  The clock; the time now when none.
     * @param  array<string, int>  $keep  Its settings of what it keeps; empty for none set.
     */
    private function destinationWriting(string $folder, ?StoppedClock $clock = null, array $keep = []): FolderBackupDestination
    {
        return new FolderBackupDestination(
            new PluginContext('FolderBackup', new PluginSettings([FolderBackupDestination::FOLDER_SETTING => $folder, ...$keep], PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'FolderBackup')->defaults()), new MemoryPluginStore),
            new ApplicationFolders([$this->application]),
            $clock ?? new StoppedClock(new \DateTimeImmutable),
        );
    }

    /**
     * The message of the refusal a destination gives when asked to store.
     *
     * @param  FolderBackupDestination  $destination  The destination.
     */
    private function refusalOf(FolderBackupDestination $destination): string
    {
        $stored = $destination->write($this->backup('refused', 'bytes'));
        $this->assertInstanceOf(Refusal::class, $stored);

        return $stored->message;
    }

    /**
     * The code of an answer that must be a refusal.
     *
     * @param  true|Refusal  $result  The answer.
     */
    private function codeOf(true|Refusal $result): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code;
    }

    /**
     * A backup of some bytes.
     *
     * @param  string  $stem  Its name's stem.
     * @param  string  $bytes  What it holds.
     * @param  BackupType  $type  What type of backup it is.
     * @param  bool  $whole  Whether it is whole.
     */
    private function backup(string $stem, string $bytes, BackupType $type = BackupType::Database, bool $whole = true): BackupObject
    {
        return new BackupObject($stem.'-'.bin2hex(random_bytes(4)).'.mhbk', $type, $this->file($bytes), strlen($bytes), hash('sha256', $bytes), $whole);
    }

    /**
     * A file of the run's own holding some bytes.
     *
     * @param  string  $bytes  What it holds.
     */
    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'folderBackup');
        $this->assertIsString($path);
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * What a folder holds, but for its marker.
     *
     * @param  string  $folder  The folder.
     * @return list<string>
     */
    private function contents(string $folder): array
    {
        return array_values(array_diff(scandir($folder) ?: [], ['.', '..', FolderBackupDestination::MARKER]));
    }

    /**
     * A new folder of the run's own, holding the marker the operator places, unless told not to.
     *
     * @param  string  $stem  Its name's stem.
     * @param  bool  $marked  Whether it holds the marker.
     */
    private function makeFolder(string $stem, bool $marked = true): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700);
        if ($marked) {
            touch($folder.'/'.FolderBackupDestination::MARKER);
        }

        return (string) realpath($folder);
    }
}
