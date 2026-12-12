<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\AuditedRecord;
use Illuminate\Support\Str;

/**
 * Which references make a record a person's beside its `person_id` (docs/design.md AUD-7), as each part
 * registers its models in its service provider: a reference a model declares with
 * {@see AuditReference::toOwner()} (a household's payer, a guardian) puts the record in the history of
 * the person it names, and one declared with {@see AuditReference::toShared()} (a household member's
 * place) leads that history on to the record it names (the household) and to what refers to it (the
 * household's memberships). The trail names a record by its type and a field by the camelCase of its
 * column, so this answers in those names. One per process, bound as a singleton.
 */
final class PersonRecordReferences
{
    /** @var array<string, true> The fields, as the trail names them, that name a person a record belongs to. */
    private array $ownerFields = [];

    /** @var array<string, array<string, string>> By the type of a record, its fields that name a record its person shares, and the type of that record. */
    private array $sharedFields = [];

    /**
     * Add the models of a part.
     *
     * @param  class-string<AuditedRecord>  ...$models  Record models that declare such references.
     *
     * @throws \LogicException When a model declares none.
     */
    public function add(string ...$models): void
    {
        foreach ($models as $model) {
            $declared = false;
            $type = (new \ReflectionClass($model))->newInstanceWithoutConstructor()->getAuditRecordType();
            foreach ($model::auditReferences() as $column => $reference) {
                if ($reference->makesItTheirs) {
                    $this->ownerFields[Str::camel($column)] = true;
                    $declared = true;
                }
                if ($reference->sharesIt && $reference->record !== null) {
                    $this->sharedFields[$type][Str::camel($column)] = (new \ReflectionClass($reference->record))->newInstanceWithoutConstructor()->getAuditRecordType();
                    $declared = true;
                }
            }
            if (! $declared) {
                throw new \LogicException("{$model} declares no reference that makes a record a person's.");
            }
        }
    }

    /**
     * The fields, as the trail names them, that name a person a record belongs to, beside `personId`.
     *
     * @return list<string>
     */
    public function ownerFields(): array
    {
        $fields = array_map('strval', array_keys($this->ownerFields));
        sort($fields);

        return $fields;
    }

    /**
     * The fields of one type of record that name a record its person shares, with that record's type.
     *
     * @param  string  $recordType  The type, as the trail names it.
     * @return array<string, string> The type referred to, by field.
     */
    public function sharedFields(string $recordType): array
    {
        return $this->sharedFields[$recordType] ?? [];
    }

    /**
     * Every type of record that has fields naming a record its person shares.
     *
     * @return list<string>
     */
    public function sharingTypes(): array
    {
        return array_map('strval', array_keys($this->sharedFields));
    }
}
