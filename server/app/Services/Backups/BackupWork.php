<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\NamedLock;
use App\Jobs\Files\RemoveKeptFile;

/**
 * One piece of backup work at a time (docs/design.md OPS-3, OPS-35): a backup, a restore test, a restore
 * and a decryption each hold the session lock `backups.work` for their whole length. It is the
 * database's own lock, held by the process's connection, so it ends with the process however that ends,
 * and nothing of it is left to expire. Work that finds it taken does nothing and says so.
 *
 * Every file the work makes in the temporary folder is named under one prefix, and whoever takes the
 * lock first removes what a killed holder left there, which only the holder could still be using, and
 * the restore test drops the scratch database a killed test left. So a process cut short leaves nothing
 * behind for long, and no recurring job is needed to find it.
 */
final readonly class BackupWork
{
    /** The lock's name. */
    public const string LOCK = 'backups.work';

    /** What every temporary file of the work begins with. */
    public const string TEMPORARY_PREFIX = 'mhbackup-';

    /**
     * @param  NamedLock  $locks  The lock wrapper.
     */
    public function __construct(private NamedLock $locks) {}

    /**
     * Take the lock, without waiting, and remove what an earlier holder left in the temporary folder.
     *
     * @return bool Whether it was taken; false when other backup work is running now.
     */
    public function begin(): bool
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return false;
        }
        foreach (glob(sys_get_temp_dir().'/'.self::TEMPORARY_PREFIX.'*') ?: [] as $leftOver) {
            if (is_file($leftOver)) {
                @unlink($leftOver);
            }
        }

        return true;
    }

    /**
     * Whether backup work runs now, anywhere. A removal of a stored file asks it, and holds back while it
     * runs ({@see RemoveKeptFile}): the one use of the lock as a read, which is safe
     * because a record removed before the work's snapshot is not in it.
     */
    public function isRunning(): bool
    {
        return $this->locks->isHeld(self::LOCK);
    }

    /**
     * Release the lock taken by {@see begin()}.
     */
    public function end(): void
    {
        $this->locks->releaseForSession(self::LOCK);
    }

    /**
     * A file in the temporary folder for the work, not made yet.
     *
     * @param  string  $work  What is working, such as `backup` or `restoreTest`.
     * @param  string  $batch  The run.
     * @param  string  $what  What the file will hold.
     */
    public function temporaryFile(string $work, string $batch, string $what): string
    {
        return sys_get_temp_dir().'/'.self::TEMPORARY_PREFIX.$work.'-'.$batch.'-'.$what.'.mhbk';
    }
}
