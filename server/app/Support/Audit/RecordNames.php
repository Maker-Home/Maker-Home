<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\Referable;
use App\Services\Audit\AuditRecordNames;

/**
 * The names a page of the audit trail gives the records its entries name, read once for the page
 * ({@see AuditRecordNames}): each record that is still there and has a name, by its type and
 * public id, and the record itself where its type is referable, so a person or a key is mentioned by its record;
 * the record a row belongs to, where its type is named through it; and the naming fields of each type that has
 * them, which name a record that is gone, or has no name of its own, by the values its entry holds.
 */
final readonly class RecordNames
{
    /**
     * @param  array<string, array<string, string>>  $names  Each name by its record's public id, by type.
     * @param  array<string, array<string, Referable>>  $records  Each referable record by its public id, by type.
     * @param  array<string, array<string, RecordParent>>  $parents  The record each row belongs to, by the row's public id, by type.
     * @param  array<string, list<string>>  $namingFields  Each type's naming fields, as an entry names its fields, where it has any.
     */
    public function __construct(
        private array $names = [],
        private array $records = [],
        private array $parents = [],
        private array $namingFields = [],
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
     * The name an entry gives its record: the record's name as it stands, else the values of its type's naming
     * fields the entry holds, after the change where it has them, else before, joined by commas; null where
     * there is neither.
     *
     * @param  string  $recordType  The type, as the trail names it.
     * @param  string  $publicId  The record's public id.
     * @param  list<AuditFieldChange>  $changes  The entry's changes.
     */
    public function nameIn(string $recordType, string $publicId, array $changes): ?string
    {
        $name = $this->name($recordType, $publicId);
        if ($name !== null || ! isset($this->namingFields[$recordType])) {
            return $name;
        }
        $values = [];
        foreach ($this->namingFields[$recordType] as $field) {
            foreach ($changes as $change) {
                if ($change->field !== $field || ! $change->shown) {
                    continue;
                }
                $value = $change->hasAfter ? $change->after : $change->before;
                if ($value !== null && $value !== '') {
                    $values[] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
        }

        return $values === [] ? null : implode(', ', $values);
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

    /**
     * The record a row belongs to; null where the row is gone, its type is not named through a parent, or it
     * refers to none.
     *
     * @param  string  $recordType  The row's type, as the trail names it.
     * @param  string  $publicId  The row's public id.
     */
    public function parent(string $recordType, string $publicId): ?RecordParent
    {
        return $this->parents[$recordType][$publicId] ?? null;
    }
}
