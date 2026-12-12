<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\AuditedRecord;

/**
 * The types of record some of whose sensitive fields are a person's (docs/design.md AUD-7, AUD-9), as
 * each part registers its own models in its service provider: the trail names a record only by its type,
 * and this says which model declares that type's person fields ({@see AuditedRecord::auditPersonFields()}).
 * A type nobody registered shows its kept-apart values to nobody. One per process, bound as a singleton.
 */
final class PersonFieldRecords
{
    /** @var array<string, class-string<AuditedRecord>> The models, by the type of record the trail names them. */
    private array $models = [];

    /**
     * Add the models of a part.
     *
     * @param  class-string<AuditedRecord>  ...$models  Record models that declare person fields.
     *
     * @throws \LogicException When a model declares none, or its type is registered already.
     */
    public function add(string ...$models): void
    {
        foreach ($models as $model) {
            if ($model::auditPersonFields() === null) {
                throw new \LogicException("{$model} declares no person fields.");
            }
            $type = (new \ReflectionClass($model))->newInstanceWithoutConstructor()->getAuditRecordType();
            if (isset($this->models[$type])) {
                throw new \LogicException("The record type {$type} is registered twice for its person fields.");
            }
            $this->models[$type] = $model;
        }
    }

    /**
     * The person fields of one type of record; null for a type none of whose fields is registered as a
     * person's.
     *
     * @param  string  $recordType  The type, as the trail names it.
     */
    public function forType(string $recordType): ?PersonFields
    {
        $model = $this->models[$recordType] ?? null;

        return $model === null ? null : $model::auditPersonFields();
    }
}
