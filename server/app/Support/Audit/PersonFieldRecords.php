<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\AuditedRecord;

/**
 * The kinds of record some of whose sensitive fields are a person's (docs/design.md AUD-7, AUD-9), as
 * each part registers its own models in its service provider: the trail names a record only by its kind,
 * and this says which model declares that kind's person fields ({@see AuditedRecord::auditPersonFields()}).
 * A kind nobody registered shows its kept-apart values to nobody. One per process, bound as a singleton.
 */
final class PersonFieldRecords
{
    /** @var array<string, class-string<AuditedRecord>> The models, by the kind of record the trail names them. */
    private array $models = [];

    /**
     * Add the models of a part.
     *
     * @param  class-string<AuditedRecord>  ...$models  Record models that declare person fields.
     *
     * @throws \LogicException When a model declares none, or its kind is registered already.
     */
    public function add(string ...$models): void
    {
        foreach ($models as $model) {
            if ($model::auditPersonFields() === null) {
                throw new \LogicException("{$model} declares no person fields.");
            }
            $kind = (new \ReflectionClass($model))->newInstanceWithoutConstructor()->auditRecordKind();
            if (isset($this->models[$kind])) {
                throw new \LogicException("The record kind {$kind} is registered twice for its person fields.");
            }
            $this->models[$kind] = $model;
        }
    }

    /**
     * The person fields of one kind of record; null for a kind none of whose fields is registered as a
     * person's.
     *
     * @param  string  $recordKind  The kind, as the trail names it.
     */
    public function forKind(string $recordKind): ?PersonFields
    {
        $model = $this->models[$recordKind] ?? null;

        return $model === null ? null : $model::auditPersonFields();
    }
}
