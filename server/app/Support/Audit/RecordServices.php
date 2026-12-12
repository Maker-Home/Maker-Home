<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\ChangedRecordsDispatcher;
use App\Support\PublicIdGenerator;

/**
 * What a record model needs from the system, reached through the guarded connection it is saved on:
 * the audit path, the chain writer that writes its entries at commit, the listener point that tells listeners which
 * records a transaction changed, and the source of its public id.
 * A model cannot take these by constructor, since Eloquent makes models.
 */
final readonly class RecordServices
{
    /**
     * @param  AuditPath  $auditPath  Collects each save's entry.
     * @param  AuditChainWriter  $chainWriter  Writes the collected entries at commit.
     * @param  PublicIdGenerator  $publicIds  Makes each new record's public id.
     * @param  ChangedRecordsDispatcher  $changedRecords  Tells listeners, at commit, which records changed.
     */
    public function __construct(
        public AuditPath $auditPath,
        public AuditChainWriter $chainWriter,
        public PublicIdGenerator $publicIds,
        public ChangedRecordsDispatcher $changedRecords,
    ) {}
}
