<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Services\Audit\AuditPath;

/**
 * One entry of the trail as a reader is shown it. Its ids are public ids; no row key is here. The one
 * record that has none is a database migration's, which the trail names by the migration's name
 * (docs/design.md OPS-11): {@see self::recordPublicId()} and {@see self::recordName()} tell them apart.
 */
final readonly class AuditEntryView
{
    /**
     * @param  string  $id  The entry's public id.
     * @param  int  $position  Its place in the chain, which is also the reader's cursor.
     * @param  \DateTimeImmutable  $at  When the change was made.
     * @param  AuditEntryType  $type  What it is about.
     * @param  AuditAction  $action  What was done to the record.
     * @param  Actor  $actor  Who did it, through what, from where.
     * @param  string  $recordType  The type of record.
     * @param  string  $recordId  The record's id as the trail keeps it: its public id, or a database migration's name.
     * @param  list<AuditFieldChange>  $changes  Each field's change.
     * @param  ?string  $transactionId  The transaction it was committed in; null for an entry written before
     *                                  the trail kept it.
     */
    public function __construct(
        public string $id,
        public int $position,
        public \DateTimeImmutable $at,
        public AuditEntryType $type,
        public AuditAction $action,
        public Actor $actor,
        public string $recordType,
        public string $recordId,
        public array $changes,
        public ?string $transactionId = null,
    ) {}

    /**
     * The id of the transaction as the trail reads it: the one it was committed in, or, for an entry
     * written before the trail kept it, the entry's own id, so such an entry is a transaction of its own.
     */
    public function transactionKey(): string
    {
        return $this->transactionId ?? $this->id;
    }

    /**
     * The record's public id, or null for a record that has none: a database migration.
     */
    public function recordPublicId(): ?string
    {
        return $this->hasNoPublicId() ? null : $this->recordId;
    }

    /**
     * The name of a record that has no public id, as the trail keeps it: a database migration's name;
     * null for a record that has a public id.
     */
    public function recordName(): ?string
    {
        return $this->hasNoPublicId() ? $this->recordId : null;
    }

    /**
     * Whether the entry is about a record that has no public id.
     */
    private function hasNoPublicId(): bool
    {
        return $this->recordType === AuditPath::DATABASE_MIGRATION;
    }
}
