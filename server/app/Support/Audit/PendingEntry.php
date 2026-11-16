<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;

/**
 * An entry the audit path has collected in an open transaction, written to the trail just before the
 * transaction commits and dropped if it rolls back.
 */
final readonly class PendingEntry
{
    /**
     * @param  AuditEntryType  $type  What it is about.
     * @param  AuditAction  $action  What was done to the record.
     * @param  Actor  $actor  Who did it, as they were at the save.
     * @param  \DateTimeImmutable  $at  When.
     * @param  string  $recordType  The type of record.
     * @param  string  $recordPublicId  The record's public id.
     * @param  string  $recordTable  The record's table.
     * @param  list<PendingChange>  $changes  Each field's change.
     */
    public function __construct(
        public AuditEntryType $type,
        public AuditAction $action,
        public Actor $actor,
        public \DateTimeImmutable $at,
        public string $recordType,
        public string $recordPublicId,
        public string $recordTable,
        public array $changes,
    ) {}
}
