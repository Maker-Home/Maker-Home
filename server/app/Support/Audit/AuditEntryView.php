<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;

/**
 * One entry of the trail as a reader is shown it. Its ids are public ids; no row key is here.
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
     * @param  string  $recordId  The record's public id.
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
}
