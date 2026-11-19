<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Services\Audit\AuditPath;

/**
 * One entry of the trail as a reader is shown it. Its ids are public ids; no row key is here. The one
 * record that has none is a database migration's, which the trail names by the migration's name
 * (docs/design.md OPS-11): {@see self::recordPublicId()} and {@see self::recordName()} tell the two apart.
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
    ) {}

    /**
     * The record's public id, or null for a record that has none, which is a database migration alone.
     */
    public function recordPublicId(): ?string
    {
        return $this->recordType === AuditPath::DATABASE_MIGRATION ? null : $this->recordId;
    }

    /**
     * The migration's name for a database migration's record, as the trail keeps it; null for a record
     * that has a public id.
     */
    public function recordName(): ?string
    {
        return $this->recordType === AuditPath::DATABASE_MIGRATION ? $this->recordId : null;
    }
}
