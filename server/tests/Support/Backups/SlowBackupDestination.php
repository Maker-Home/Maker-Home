<?php

declare(strict_types=1);

namespace Tests\Support\Backups;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\StoredBackup;
use App\Support\Refusal;

/**
 * A backup destination whose every call takes the time the test gives it, moved on a clock the test
 * holds, for the limits the plugin guard holds each call to. It keeps nothing.
 */
final readonly class SlowBackupDestination implements BackupDestinationInterface
{
    /**
     * @param  \Closure(): void  $takeTime  Moves the test's clock on by the time one call takes.
     */
    public function __construct(private \Closure $takeTime) {}

    /**
     * Pass, after the time.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        ($this->takeTime)();

        return new SelfTestResult(true, 'It answered, slowly.');
    }

    /**
     * Take a backup, after the time.
     *
     * @param  BackupObject  $backup  The backup.
     */
    #[\Override]
    public function write(BackupObject $backup): StoredBackup
    {
        ($this->takeTime)();

        return new StoredBackup($backup->name, $backup->type, $backup->sizeBytes, $backup->sha256, new \DateTimeImmutable, 'slow:'.$backup->name, $backup->whole);
    }

    /**
     * Download a backup, after the time.
     *
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $toPath  The local file, which is left as it is.
     */
    #[\Override]
    public function download(StoredBackup $backup, string $toPath): true
    {
        ($this->takeTime)();

        return true;
    }

    /**
     * It holds nothing.
     *
     * @return list<StoredBackup>
     */
    #[\Override]
    public function list(): array
    {
        return [];
    }

    /**
     * Delete nothing.
     *
     * @param  StoredBackup  $backup  The backup.
     */
    #[\Override]
    public function delete(StoredBackup $backup): true|Refusal
    {
        return true;
    }
}
