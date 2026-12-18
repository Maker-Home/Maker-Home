<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\AuditPath;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonFields;
use Illuminate\Database\Eloquent\Builder;

/**
 * Makes an Eloquent model a record: every insert, update and delete of it goes through the one audit
 * path, {@see AuditPath} (docs/design.md AUD-1, AUD-9).
 *
 * It takes over the three places Eloquent writes a model's row, which every save, update, touch, delete
 * and destroy reaches, with or without model events. A save outside a transaction, or with nobody known
 * to be acting, throws before anything is written. The model implements
 * {@see AuditedRecord}, declaring the audit class of every column, and uses
 * {@see HasPublicId}. PHP itself refuses a model that uses this trait without implementing
 * {@see AuditedRecord}: the trait's `auditReferences()` and `getAuditRecordType()` carry `#[\Override]`, and
 * with no PHP interface method to replace the class is not declared. Anything that writes the model's table without these three (a mass update through
 * its query, `increment()`, `insert()`, `upsert()`, a raw statement) is refused by the write guard.
 */
trait Audited
{
    /**
     * The columns that refer to other rows: none, unless the model declares them.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [];
    }

    /**
     * The model's declared classes, with the created-at and updated-at columns Laravel writes excluded
     * where the model declares no class for them (AUD-9): the entry carries its own time, so neither says
     * anything a reader needs. A model whose timestamps are its own declares them itself.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditColumnClasses(): array
    {
        $classes = static::auditClasses();
        $model = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        if (! $model->usesTimestamps()) {
            return $classes;
        }
        foreach ([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] as $column) {
            if (is_string($column) && ! isset($classes[$column])) {
                $classes[$column] = AuditClass::Excluded;
            }
        }

        return $classes;
    }

    /**
     * No field of the record is a person's, unless the model declares them.
     */
    #[\Override]
    public static function auditPersonFields(): ?PersonFields
    {
        return null;
    }

    /**
     * No column names the record but its public id, unless the model declares them.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return [];
    }

    /**
     * No record this row belongs to names it in the trail, unless the model declares the column.
     */
    #[\Override]
    public static function auditParent(): ?string
    {
        return null;
    }

    /**
     * The type of record, as the trail names it: the class's short name, lower camel case.
     */
    #[\Override]
    public function getAuditRecordType(): string
    {
        return lcfirst((new \ReflectionClass($this))->getShortName());
    }

    /**
     * Insert the row through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the insert cannot be recorded.
     */
    #[\Override]
    protected function performInsert(Builder $query): bool
    {
        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Created, fn (): bool => parent::performInsert($query));
    }

    /**
     * Update the row through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update cannot be recorded.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Delete the row through the audit path.
     *
     * @throws AuditPathViolation When the delete cannot be recorded.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        $this->auditedConnection()->recordServices()->auditPath->write($this, AuditAction::Deleted, function (): bool {
            parent::performDeleteOnModel();

            return true;
        });
    }

    /**
     * The guarded connection the model is saved on.
     *
     * @throws AuditPathViolation When it is any other.
     */
    private function auditedConnection(): AuditedConnection
    {
        $connection = $this->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('A record is saved only on the guarded PostgreSQL connection.');
        }

        return $connection;
    }
}
