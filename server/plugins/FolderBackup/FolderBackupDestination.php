<?php

declare(strict_types=1);

namespace Plugins\FolderBackup;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\BackupRetention;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\BackupType;
use App\Support\Api\StandardRefusals;
use App\Support\Backups\ApplicationFolders;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The folder backup destination (OPS-34): a folder, set in its settings, on another disk or a network
 * drive, where getting a copy off the premises is left to how that folder is set up.
 *
 * In the containers the folder is the backups volume, at /var/lib/makerhome/backups in every server
 * service. It is used only when it holds the marker file `.mh-backup-folder`, which the operator places on
 * the drive itself once: a drive that is not mounted leaves an empty folder where it should be, on the
 * server's own disk, and without the marker that folder is refused, so no backup is written to the disk it
 * is meant to outlive; a folder that is not an absolute path to a folder that exists, or that is inside the
 * application's own folders, is refused too. Each backup is two files in the folder, the backup under its
 * own name and `<name>.meta.json` beside it, which says what it holds, its size, its SHA-256, when it
 * was stored and whether it is whole (a description without that is read as whole), so the folder is listed without reading every backup through. A backup is copied in under a
 * hidden name, forced to the disk, checked against its SHA-256 and only then given its own name, so a copy
 * cut short never stands as a backup; its description is written the same way, a backup whose description
 * cannot be written is removed again rather than left unlisted, and the folder itself is then forced to the
 * disk, so both names stand after a power cut once the store has answered. The hidden copies a killed store
 * left behind are removed by the next store. It holds no schedule. It keeps what it holds by its three
 * settings, the last backup of each day, week and month for so many of each ({@see BackupRetention}, in
 * the organization's time zone), and removes the rest after each backup it stores; a removal that fails is
 * left for the next.
 */
final readonly class FolderBackupDestination implements BackupDestinationInterface
{
    /** The setting that names the folder. */
    public const string FOLDER_SETTING = 'folder';

    /** The setting of how many days the last backup of each is kept. */
    public const string KEEP_DAILY_SETTING = 'keepDaily';

    /** The setting of how many weeks the last backup of each is kept. */
    public const string KEEP_WEEKLY_SETTING = 'keepWeekly';

    /** The setting of how many months the last backup of each is kept. */
    public const string KEEP_MONTHLY_SETTING = 'keepMonthly';

    /** The days kept where the setting is empty. */
    public const int DEFAULT_KEEP_DAILY = 7;

    /** The weeks kept where the setting is empty. */
    public const int DEFAULT_KEEP_WEEKLY = 12;

    /** The months kept where the setting is empty. */
    public const int DEFAULT_KEEP_MONTHLY = 6;

    /** The file the operator places in the folder, on the drive itself, once. */
    public const string MARKER = '.mh-backup-folder';

    /** What ends the name of a backup's description. */
    private const string META_SUFFIX = '.meta.json';

    /**
     * @param  PluginContext  $context  Its settings.
     * @param  ApplicationFolders  $application  The folders it refuses to write inside.
     * @param  ClockInterface  $clock  When a backup is stored.
     */
    public function __construct(
        private PluginContext $context,
        private ApplicationFolders $application,
        private ClockInterface $clock,
    ) {}

    /**
     * Whether the folder is set, fit and can be written, by writing a file there and removing it.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return new SelfTestResult(false, $folder->message);
        }
        $probe = $folder.'/.probe-'.bin2hex(random_bytes(6));
        if (@file_put_contents($probe, 'probe') !== 5) {
            return new SelfTestResult(false, "The folder {$folder} cannot be written by the server's account.");
        }
        unlink($probe);

        return new SelfTestResult(true, "The folder {$folder} can be written.");
    }

    /**
     * Copy a backup into the folder, once for each name and checksum.
     *
     * @param  BackupObject  $backup  The backup.
     * @return StoredBackup|Refusal A refusal with code `unavailable` when the folder is not fit or the copy
     *                              cannot be made whole.
     */
    #[\Override]
    public function write(BackupObject $backup): StoredBackup|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        foreach (glob($folder.'/.*.partial') ?: [] as $leftOver) {
            if (is_file($leftOver)) {
                @unlink($leftOver);
            }
        }
        $target = $folder.'/'.$backup->name;
        $existing = $this->described($folder, $backup->name);
        if ($existing !== null && $existing->sha256 === $backup->sha256 && is_file($target)) {
            return $existing;
        }
        $partial = $folder.'/.'.$backup->name.'.partial';
        if (! @copy($backup->localPath, $partial) || ! self::forceToDisk($partial)) {
            @unlink($partial);

            return $this->unavailable("The backup could not be copied into {$folder}: it may be full or not writable.");
        }
        if (hash_file('sha256', $partial) !== $backup->sha256) {
            unlink($partial);

            return $this->unavailable("The copy in {$folder} does not match the backup it was created from.");
        }
        $stored = new StoredBackup(
            $backup->name,
            $backup->type,
            (int) filesize($partial),
            $backup->sha256,
            CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable(),
            $target,
            $backup->whole,
        );
        if (! @rename($partial, $target)) {
            @unlink($partial);

            return $this->unavailable("The backup could not be given its name in {$folder}.");
        }
        if (! $this->describe($folder, $stored)) {
            @unlink($target);

            return $this->unavailable("The backup's description could not be written in {$folder}, so the backup was removed again.");
        }
        // The two names stand after a power cut only once the folder that holds them is forced to the disk too.
        if (! self::forceToDisk($folder)) {
            @unlink($target);
            @unlink($folder.'/'.$stored->name.self::META_SUFFIX);

            return $this->unavailable("The folder {$folder} could not be forced to the disk, so the backup was removed again.");
        }
        $this->prune();

        return $stored;
    }

    /**
     * Download a backup the folder holds to a local file.
     *
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $toPath  The local file to write.
     * @return true|Refusal A refusal with code `notFound` when the folder does not hold it, `unavailable`
     *                      when the folder is not fit or the copy fails.
     */
    #[\Override]
    public function download(StoredBackup $backup, string $toPath): true|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        $source = $folder.'/'.$backup->name;
        if (! is_file($source)) {
            return StandardRefusals::notFound();
        }

        return @copy($source, $toPath) ? true : $this->unavailable('The backup could not be copied out of the folder.');
    }

    /**
     * The backups the folder holds, the newest first.
     *
     * @return list<StoredBackup>|Refusal A refusal with code `unavailable` when the folder is not fit.
     */
    #[\Override]
    public function list(): array|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        $held = [];
        foreach (glob($folder.'/*'.self::META_SUFFIX) ?: [] as $metaFile) {
            $stored = $this->described($folder, substr(basename($metaFile), 0, -strlen(self::META_SUFFIX)));
            if ($stored !== null && is_file($folder.'/'.$stored->name)) {
                $held[] = $stored;
            }
        }
        usort($held, static fn (StoredBackup $one, StoredBackup $other): int => [$other->storedAt, $other->name] <=> [$one->storedAt, $one->name]);

        return $held;
    }

    /**
     * Delete a backup and its description from the folder.
     *
     * @param  StoredBackup  $backup  The backup.
     * @return true|Refusal A refusal with code `notFound` when the folder does not hold it, `unavailable`
     *                      when the folder is not fit.
     */
    #[\Override]
    public function delete(StoredBackup $backup): true|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        $file = $folder.'/'.$backup->name;
        if (! is_file($file)) {
            return StandardRefusals::notFound();
        }
        unlink($file);
        @unlink($file.self::META_SUFFIX);

        return true;
    }

    /**
     * Remove what the retention policy its settings set does not keep. A removal that fails is left for the
     * next backup stored.
     */
    private function prune(): void
    {
        $held = $this->list();
        if ($held instanceof Refusal) {
            return;
        }
        $policy = new BackupRetention(
            $this->keep(self::KEEP_DAILY_SETTING, self::DEFAULT_KEEP_DAILY),
            $this->keep(self::KEEP_WEEKLY_SETTING, self::DEFAULT_KEEP_WEEKLY),
            $this->keep(self::KEEP_MONTHLY_SETTING, self::DEFAULT_KEEP_MONTHLY),
            $this->context->timeZone,
        );
        foreach ($policy->toRemove($held) as $backup) {
            $this->delete($backup);
        }
    }

    /**
     * One of the three numbers of the retention policy, its default where the setting is empty or below 0.
     *
     * @param  string  $setting  The setting.
     * @param  int  $default  Its default.
     */
    private function keep(string $setting, int $default): int
    {
        $set = $this->context->settings->integer($setting);

        return $set === null || $set < 0 ? $default : $set;
    }

    /**
     * The folder, as set and found fit, without a closing slash.
     *
     * @return string|Refusal A refusal with code `unavailable` saying what is wrong with it.
     */
    private function folder(): string|Refusal
    {
        $set = $this->context->settings->text(self::FOLDER_SETTING);
        if ($set === null || trim($set) === '') {
            return $this->unavailable('No folder is set for backups.');
        }
        if (! str_starts_with($set, '/')) {
            return $this->unavailable("The backup folder {$set} is not an absolute path.");
        }
        if (! is_dir($set)) {
            return $this->unavailable("The backup folder {$set} does not exist or is not a folder.");
        }
        $inside = $this->application->holding($set);
        if ($inside !== null) {
            return $this->unavailable("The backup folder {$set} is inside the application's own folder {$inside}, so it would be lost with it. Choose a folder on another disk or a network drive.");
        }
        if (! is_file(rtrim($set, '/').'/'.self::MARKER)) {
            return $this->unavailable("The backup folder {$set} holds no marker file ".self::MARKER.': the drive may not be mounted. Once it is, the operator creates that file in the folder on the drive itself, once.');
        }

        return rtrim((string) realpath($set), '/');
    }

    /**
     * A backup as its description in the folder says; null when it has none that reads.
     *
     * @param  string  $folder  The folder.
     * @param  string  $name  The backup's name.
     */
    private function described(string $folder, string $name): ?StoredBackup
    {
        $text = @file_get_contents($folder.'/'.$name.self::META_SUFFIX);
        $data = is_string($text) ? json_decode($text, true) : null;
        if (! is_array($data) || ($data['name'] ?? null) !== $name || ! is_int($data['sizeBytes'] ?? null) || ! is_string($data['sha256'] ?? null) || ! is_string($data['storedAt'] ?? null)) {
            return null;
        }
        $named = $data['type'] ?? $data['kind'] ?? null;
        $type = BackupType::tryFrom(is_string($named) ? $named : '');
        if ($type === null) {
            return null;
        }
        try {
            return new StoredBackup($name, $type, $data['sizeBytes'], $data['sha256'], new \DateTimeImmutable($data['storedAt']), $folder.'/'.$name, ($data['whole'] ?? true) !== false);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Write a backup's description beside it.
     *
     * @param  string  $folder  The folder.
     * @param  StoredBackup  $stored  The backup.
     * @return bool Whether it was written whole.
     */
    private function describe(string $folder, StoredBackup $stored): bool
    {
        $text = json_encode([
            'name' => $stored->name,
            'type' => $stored->type->value,
            'sizeBytes' => $stored->sizeBytes,
            'sha256' => $stored->sha256,
            'storedAt' => $stored->storedAt->format('Y-m-d\TH:i:s.uP'),
            'whole' => $stored->whole,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $partial = $folder.'/.'.$stored->name.self::META_SUFFIX.'.partial';

        if (@file_put_contents($partial, $text) === strlen($text) && self::forceToDisk($partial) && @rename($partial, $folder.'/'.$stored->name.self::META_SUFFIX)) {
            return true;
        }
        @unlink($partial);

        return false;
    }

    /**
     * Force a file's bytes, or a folder's names, to the disk, so that after a power cut a file under its
     * own name is whole and the name stands.
     *
     * @param  string  $path  The file or the folder.
     * @return bool Whether the disk took them.
     */
    private static function forceToDisk(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $synced = fsync($handle);
        fclose($handle);

        return $synced;
    }

    /**
     * The refusal of a folder that cannot be used now.
     *
     * @param  string  $message  What is wrong, for an admin.
     */
    private function unavailable(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'The backup destination cannot take or give a backup now; its own test says why.');
    }
}
