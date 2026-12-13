<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\Referable;
use App\Services\Audit\AuditRecordNames;

/**
 * The names a page of the audit trail gives the records its entries name, read once for the page
 * ({@see AuditRecordNames}): each record that is still there and has a name, by its type and
 * public id, and the record itself where its type is referable, so a person or a key is mentioned by its record.
 */
final readonly class RecordNames
{
    /**
     * @param  array<string, array<string, string>>  $names  Each name by its record's public id, by type.
     * @param  array<string, array<string, Referable>>  $records  Each referable record by its public id, by type.
     */
    public function __construct(
        private array $names = [],
        private array $records = [],
    ) {}

    /**
     * A record's name; null where it is gone, or its type has no name.
     *
     * @param  string  $recordType  The type, as the trail names it.
     * @param  string  $publicId  The record's public id.
     */
    public function name(string $recordType, string $publicId): ?string
    {
        return $this->names[$recordType][$publicId] ?? null;
    }

    /**
     * A referable record; null where it is gone, or its type is not referable.
     *
     * @param  string  $recordType  The type, as the trail names it.
     * @param  string  $publicId  The record's public id.
     */
    public function record(string $recordType, string $publicId): ?Referable
    {
        return $this->records[$recordType][$publicId] ?? null;
    }
}
