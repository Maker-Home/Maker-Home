<?php

declare(strict_types=1);

namespace App\Jobs\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Backups\BackupWork;
use App\Services\Files\StoredFiles;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Removes a file from the storage plugin that keeps it, once the change that removed its record has
 * committed (docs/design.md SEC-17, section 5.5): pushed in that change's transaction, so a change that
 * rolls back pushes nothing and the file stays with its record. A file already gone is removed; a
 * plugin that cannot remove it now fails the try, which the queue tries again and, after its last
 * try, keeps as a failed job a person can see and try again.
 *
 * While backup work runs ({@see BackupWork}) nothing is removed: the job pushes a fresh copy of itself
 * for later, which costs no try, and ends. A backup reads its files after its snapshot of the database
 * has closed, so a record that snapshot holds keeps its bytes until the backup has read them, and a file
 * a backup could not read is always a fault (docs/design.md OPS-3). A record removed and committed
 * before a backup takes its snapshot is not in it, so a removal already under way when the work begins
 * takes nothing a backup needs; a restore puts back no file whose record a removal took meanwhile.
 */
final class RemoveKeptFile extends QueuedJob
{
    /** How long a removal held back by backup work waits before it looks again, in seconds. */
    public const int HELD_SECONDS = 300;

    /**
     * @param  int  $pluginRecordId  The record of the plugin that keeps it.
     * @param  string  $location  Where it keeps it.
     * @param  int  $keptSizeBytes  The size of what it keeps.
     * @param  string  $keptSha256  The SHA-256 of what it keeps, in hex.
     */
    public function __construct(
        public readonly int $pluginRecordId,
        public readonly string $location,
        public readonly int $keptSizeBytes,
        public readonly string $keptSha256,
    ) {}

    /**
     * Remove it, or, while backup work runs, push it again for later.
     *
     * @param  StoredFiles  $files  The stored files.
     * @param  BackupWork  $work  Whether backup work runs now.
     * @param  Dispatcher  $jobs  Pushes it again.
     *
     * @throws \RuntimeException When the plugin cannot remove it now, so the queue tries again.
     */
    public function handle(StoredFiles $files, BackupWork $work, Dispatcher $jobs): void
    {
        if ($work->isRunning()) {
            $jobs->dispatch((new self($this->pluginRecordId, $this->location, $this->keptSizeBytes, $this->keptSha256))->onQueue($this->queue)->delay(self::HELD_SECONDS));

            return;
        }
        $removed = $files->removeKept($this->pluginRecordId, new StorageEntry($this->location, $this->keptSizeBytes, $this->keptSha256));
        if ($removed instanceof Refusal) {
            throw new \RuntimeException("The storage plugin could not remove the file now: {$removed->message}");
        }
    }
}
