<?php

declare(strict_types=1);

namespace App\Jobs\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Files\StoredFiles;
use App\Support\Refusal;

/**
 * Removes a file from the storage provider that keeps it, once the change that removed its record has
 * committed (docs/design.md SEC-17, section 5.5): pushed in that change's transaction, so a change that
 * rolls back pushes nothing and the file stays with its record. A file already gone is removed; a
 * provider that cannot remove it now fails the try, which the queue tries again and, after its last
 * try, keeps as a failed job a person can see and try again.
 */
final class RemoveKeptFile extends QueuedJob
{
    /**
     * @param  int  $providerRecordId  The record of the provider that keeps it.
     * @param  string  $location  Where it keeps it.
     * @param  int  $keptSizeBytes  The size of what it keeps.
     * @param  string  $keptSha256  The SHA-256 of what it keeps, in hex.
     */
    public function __construct(
        public readonly int $providerRecordId,
        public readonly string $location,
        public readonly int $keptSizeBytes,
        public readonly string $keptSha256,
    ) {}

    /**
     * Remove it.
     *
     * @param  StoredFiles  $files  The stored files.
     *
     * @throws \RuntimeException When the provider cannot remove it now, so the queue tries again.
     */
    public function handle(StoredFiles $files): void
    {
        $removed = $files->removeKept($this->providerRecordId, new StorageEntry($this->location, $this->keptSizeBytes, $this->keptSha256));
        if ($removed instanceof Refusal) {
            throw new \RuntimeException("The storage provider could not remove the file now: {$removed->message}");
        }
    }
}
