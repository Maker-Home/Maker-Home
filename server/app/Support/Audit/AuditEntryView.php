<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Services\Audit\AuditPath;

/**
 * One entry of the trail as a reader is shown it. Its ids are public ids; no row key is here. The two
 * records that have none are a database migration's, which the trail names by the migration's name
 * (docs/design.md OPS-11), and a read of who is in the building, named by its type (SEC-67):
 * {@see self::recordPublicId()} and {@see self::recordName()} tell them apart.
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
     * @param  string  $recordId  The record's id as the trail keeps it: its public id, a database migration's name, or the roster's type.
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
     * The record's public id, or null for a record that has none: a database migration, or a read of who
     * is in the building.
     */
    public function recordPublicId(): ?string
    {
        return $this->hasNoPublicId() ? null : $this->recordId;
    }

    /**
     * The name of a record that has no public id, as the trail keeps it: a database migration's name, or
     * the roster's type; null for a record that has a public id.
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
        return in_array($this->recordType, [AuditPath::DATABASE_MIGRATION, AuditPath::BUILDING_ROSTER], true);
    }
}
