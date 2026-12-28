<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunType;
use App\Enums\Integrations\BackupType;

/**
 * One row of `backup_runs` (OPS-3, OPS-35, OPS-36): a backup of the database or of the
 * audit trail, or a restore test, with what it was, where it went and how it ended.
 */
final readonly class BackupRunRecord
{
    /**
     * @param  string  $batch  The run it was part of: a backup of the database and its audit copy share one.
     * @param  BackupRunType  $type  A backup or a restore test.
     * @param  BackupType  $contents  What was backed up or restored.
     * @param  BackupOutcome  $outcome  How it ended.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  \DateTimeImmutable  $finishedAt  When it ended.
     * @param  ?string  $name  The backup's name; null when it failed before it had one.
     * @param  ?int  $sizeBytes  The encrypted file's size.
     * @param  ?string  $sha256  The encrypted file's SHA-256, in hex.
     * @param  ?string  $destination  The destination plugin's name.
     * @param  ?string  $location  Where the destination keeps it, in its own terms.
     * @param  ?\DateTimeImmutable  $storedAt  When the destination stored it.
     * @param  ?array<string, int>  $tableRows  For a database backup, each table's rows at the dump.
     * @param  ?int  $auditLastSequence  For an audit copy, the place of its last entry; 0 for none.
     * @param  ?string  $auditLastFingerprint  For an audit copy, its last entry's fingerprint.
     * @param  ?string  $forPersonId  The person it was made for, when a person asked for it.
     * @param  ?string  $detail  What went wrong, or what a restore test found.
     * @param  ?int  $id  The row's key, once stored.
     */
    public function __construct(
        public string $batch,
        public BackupRunType $type,
        public BackupType $contents,
        public BackupOutcome $outcome,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $finishedAt,
        public ?string $name = null,
        public ?int $sizeBytes = null,
        public ?string $sha256 = null,
        public ?string $destination = null,
        public ?string $location = null,
        public ?\DateTimeImmutable $storedAt = null,
        public ?array $tableRows = null,
        public ?int $auditLastSequence = null,
        public ?string $auditLastFingerprint = null,
        public ?string $forPersonId = null,
        public ?string $detail = null,
        public ?int $id = null,
    ) {}

    /**
     * The backup as the destination holds it, whole unless it is a backup of the stored files that did not succeed; null for a row that stored nothing.
     */
    public function stored(): ?StoredBackup
    {
        if ($this->name === null || $this->sizeBytes === null || $this->sha256 === null || $this->location === null) {
            return null;
        }

        return new StoredBackup($this->name, $this->contents, $this->sizeBytes, $this->sha256, $this->storedAt ?? $this->finishedAt, $this->location, $this->contents !== BackupType::StoredFiles || $this->outcome === BackupOutcome::Succeeded);
    }
}
