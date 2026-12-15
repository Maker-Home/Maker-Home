<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Support\Audit\RecordNames;
use Illuminate\Database\Eloquent\Model;

/**
 * The names the audit trail gives the records it names by id (docs/design.md AUD-7): a person's display name,
 * a key's name, a session's title, read from the records as they stand when the trail is read. The entries
 * themselves keep ids alone and never change (AUD-1, AUD-6).
 *
 * Each part registers its own models in its service provider: a model that is {@see Referable} is named by
 * {@see Referable::referenceName()}, and a model whose name its part works out from other records is
 * registered with the reader that works it out for many at once. A type nobody registered gives no names.
 * Each type's names cost one statement for its rows, and what its part's reader asks for all of them,
 * however many entries name it. One per process, bound as a singleton.
 */
final class AuditRecordNames
{
    /** @var array<string, array{class-string<Model&AuditedRecord>, ?\Closure(list<Model>): array<string, string>}> The models and their readers, by the type of record the trail names them. */
    private array $types = [];

    /**
     * Add the models of a part that are named as a reference names them.
     *
     * @param  class-string<Model&AuditedRecord&Referable>  ...$models  Record models.
     *
     * @throws \LogicException When a model's type is registered already.
     */
    public function add(string ...$models): void
    {
        foreach ($models as $model) {
            $this->register($model, null);
        }
    }

    /**
     * Add a model whose name its part works out from other records.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The record model.
     * @param  \Closure(list<Model>): array<string, string>  $names  Given the records found, each one's name by its public id.
     *
     * @throws \LogicException When its type is registered already.
     */
    public function addNamedBy(string $model, \Closure $names): void
    {
        $this->register($model, $names);
    }

    /**
     * The name of each record that is still there, of each type that has names, and the record itself where its
     * type is referable.
     *
     * @param  array<string, list<string>>  $idsByType  The records' public ids, by the type the trail names them.
     */
    public function of(array $idsByType): RecordNames
    {
        $names = [];
        $referable = [];
        foreach ($idsByType as $type => $ids) {
            if ($ids === [] || ! isset($this->types[$type])) {
                continue;
            }
            [$model, $reader] = $this->types[$type];
            /** @var list<Model&AuditedRecord> $records */
            $records = array_values($model::query()->whereIn('public_id', array_values(array_unique($ids)))->get()->all());
            if ($reader !== null) {
                $names[$type] = $reader($records);

                continue;
            }
            foreach ($records as $record) {
                /** @var Model&AuditedRecord&Referable $record */
                $names[$type][$record->referenceId()->value] = $record->referenceName();
                $referable[$type][$record->referenceId()->value] = $record;
            }
        }

        return new RecordNames($names, $referable);
    }

    /**
     * Whether a type of record is registered.
     *
     * @param  string  $recordType  The type, as the trail names it.
     */
    public function has(string $recordType): bool
    {
        return isset($this->types[$recordType]);
    }

    /**
     * Register one model under its type.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model.
     * @param  ?\Closure(list<Model>): array<string, string>  $names  Its part's reader; null where it is referable.
     *
     * @throws \LogicException When its type is registered already.
     */
    private function register(string $model, ?\Closure $names): void
    {
        $type = (new \ReflectionClass($model))->newInstanceWithoutConstructor()->getAuditRecordType();
        if (isset($this->types[$type])) {
            throw new \LogicException("The record type {$type} is registered twice for its name.");
        }
        $this->types[$type] = [$model, $names];
    }
}
