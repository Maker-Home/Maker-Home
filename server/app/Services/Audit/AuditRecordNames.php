<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Support\Audit\RecordNames;
use App\Support\Audit\RecordParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The names the audit trail gives the records it names by id (docs/design.md AUD-7): a person's display name,
 * a key's name, a session's title, read from the records as they stand when the trail is read. The entries
 * themselves keep ids alone and never change (AUD-1, AUD-6).
 *
 * Each part registers its own models in its service provider, each in one of three ways: a model that is
 * {@see Referable} is named by {@see Referable::referenceName()}; a model whose name its part works out from
 * other records is registered with the reader that works it out for many at once; and a row that belongs to a
 * parent record, which declares the column that refers to it ({@see AuditedRecord::auditParent()}), is named
 * through that parent: its parent is given beside it, named by the parent type's own registration, one level
 * up. A row of a type with a name of its own that declares a parent is given that parent beside its name: a
 * message is named by its notification and its channel, under its person. A type nobody registered gives no names. A record that is gone, or whose type has no name of its own, is
 * named by the values of its naming fields its entry holds, where its type has any. Each type's names cost one
 * statement for its rows, and what its part's reader, or its parents' type, asks for all of them, however many
 * entries name it. One per process, bound as a singleton.
 */
final class AuditRecordNames
{
    /** @var array<string, array{class-string<Model&AuditedRecord>, ?\Closure(list<Model>): array<string, string>, bool}> The models, their readers and whether each is named through its parent, by the type of record the trail names them. */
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
            $this->register($model, null, false);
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
        $this->register($model, $names, false);
    }

    /**
     * Add the models of a part whose rows the trail names through the record each belongs to, the column each
     * declares ({@see AuditedRecord::auditParent()}).
     *
     * @param  class-string<Model&AuditedRecord>  ...$models  Record models.
     *
     * @throws \LogicException When a model declares no parent, or its type is registered already.
     */
    public function addThroughParent(string ...$models): void
    {
        foreach ($models as $model) {
            if ($model::auditParent() === null) {
                throw new \LogicException("The record model {$model} declares no parent to be named through.");
            }
            $this->register($model, null, true);
        }
    }

    /**
     * The name of each record that is still there, of each type that has names, and the record itself where its
     * type is referable; the parent of each row whose model declares one; and the naming fields of each type.
     *
     * @param  array<string, list<string>>  $idsByType  The records' public ids, by the type the trail names them.
     */
    public function of(array $idsByType): RecordNames
    {
        $names = [];
        $referable = [];
        $parents = [];
        $namingFields = [];
        foreach ($idsByType as $type => $ids) {
            if ($ids === [] || ! isset($this->types[$type])) {
                continue;
            }
            [$model, , $throughParent] = $this->types[$type];
            $fields = array_map(static fn (string $column): string => Str::camel($column), $model::auditNamingFields());
            if ($fields !== []) {
                $namingFields[$type] = $fields;
            }
            /** @var list<Model&AuditedRecord> $records */
            $records = array_values($model::query()->whereIn('public_id', array_values(array_unique($ids)))->get()->all());
            if ($records === []) {
                continue;
            }
            if ($model::auditParent() !== null) {
                $parents[$type] = $this->parentsOf($model, $records);
            }
            if ($throughParent) {
                continue;
            }
            $names[$type] = $this->namesOf($type, $records);
            if ($this->types[$type][1] === null) {
                foreach ($records as $record) {
                    /** @var Model&AuditedRecord&Referable $record */
                    $referable[$type][$record->referenceId()->value] = $record;
                }
            }
        }

        return new RecordNames($names, $referable, $parents, $namingFields);
    }

    /**
     * The names of rows of a type named by its own name or its part's, by their row keys, for a part's reader
     * that names a record by the records it refers to: a registration by its person and its session. A row
     * that is gone, or of a type with no name of its own, is left out.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model of the rows.
     * @param  list<int>  $rowKeys  Their row keys.
     * @return array<int, string> Each name by its row key.
     */
    public function namesByRowKey(string $model, array $rowKeys): array
    {
        $type = self::typeOf($model);
        if ($rowKeys === [] || ! isset($this->types[$type]) || $this->types[$type][2]) {
            return [];
        }
        $records = $this->rows($model, $rowKeys);
        $names = $this->namesOf($type, $records);
        $byKey = [];
        foreach ($records as $record) {
            $name = $names[(string) $record->getAttribute('public_id')] ?? null;
            if ($name !== null) {
                $byKey[(int) $record->getKey()] = $name;
            }
        }

        return $byKey;
    }

    /**
     * A part's reader that names each record by the names of two records it refers to, with words between
     * them: a registration as "{person} for {session}", a membership as "{person}: {plan}". Each of the two is
     * named by its type's own registration, in one statement for all; where one has no name, the record is
     * named by the other alone.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model named.
     * @param  string  $first  The column of the first record named, one of its references to a record.
     * @param  string  $between  The words between the two names.
     * @param  string  $second  The column of the second.
     * @return \Closure(list<Model>): array<string, string>
     *
     * @throws \LogicException When a column is not one of the model's references to a record.
     */
    public function joining(string $model, string $first, string $between, string $second): \Closure
    {
        $firstModel = self::referredModel($model, $first);
        $secondModel = self::referredModel($model, $second);

        return function (array $records) use ($first, $between, $second, $firstModel, $secondModel): array {
            /** @var list<Model> $records */
            $keys = static fn (string $column): array => array_values(array_filter(array_map(static fn (Model $record): mixed => $record->getAttribute($column), $records), is_int(...)));
            $firstNames = $this->namesByRowKey($firstModel, $keys($first));
            $secondNames = $this->namesByRowKey($secondModel, $keys($second));
            $named = [];
            foreach ($records as $record) {
                $one = $firstNames[$record->getAttribute($first)] ?? null;
                $two = $secondNames[$record->getAttribute($second)] ?? null;
                $name = $one !== null && $two !== null ? $one.$between.$two : ($one ?? $two);
                if ($name !== null) {
                    $named[(string) $record->getAttribute('public_id')] = $name;
                }
            }

            return $named;
        };
    }

    /**
     * A part's reader that names each record by what it holds itself: an agreement by its name, a payout by
     * its reference. A record it gives no name, or an empty one, is left out.
     *
     * @template T of Model
     *
     * @param  \Closure(T): ?string  $name  The name of one record.
     * @return \Closure(list<Model>): array<string, string>
     */
    public static function each(\Closure $name): \Closure
    {
        return static function (array $records) use ($name): array {
            $named = [];
            foreach ($records as $record) {
                /** @var T $record */
                $one = $name($record);
                if ($one !== null && $one !== '') {
                    $named[(string) $record->getAttribute('public_id')] = $one;
                }
            }

            return $named;
        };
    }

    /**
     * A part's reader that names each record by the name of a record it refers to: a household by its payer,
     * a requirement by the certification or the area that holds it. Where several columns are given, the
     * first that refers to a record with a name gives it. Each referred type is named by its own
     * registration, in one statement for all.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model named.
     * @param  string  ...$columns  The columns, each one of its references to a record.
     * @return \Closure(list<Model>): array<string, string>
     *
     * @throws \LogicException When a column is not one of the model's references to a record.
     */
    public function byReference(string $model, string ...$columns): \Closure
    {
        $referred = [];
        foreach ($columns as $column) {
            $referred[$column] = self::referredModel($model, $column);
        }

        return function (array $records) use ($referred): array {
            /** @var list<Model> $records */
            $names = [];
            foreach ($referred as $column => $referredModel) {
                $names[$column] = $this->namesByRowKey($referredModel, self::keysIn($records, $column));
            }
            $named = [];
            foreach ($records as $record) {
                foreach (array_keys($referred) as $column) {
                    $name = $names[$column][$record->getAttribute($column)] ?? null;
                    if ($name !== null) {
                        $named[(string) $record->getAttribute('public_id')] = $name;

                        break;
                    }
                }
            }

            return $named;
        };
    }

    /**
     * A part's reader that names each record by what it holds itself and the name of a record it refers to,
     * with words between them: a credit as "$20.00 for {payer}". Where one of the two has no name, the record
     * is named by the other alone.
     *
     * @template T of Model
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model named.
     * @param  \Closure(T): ?string  $own  What the record holds, in words.
     * @param  string  $between  The words between the two.
     * @param  string  $column  The column of the record named after them, one of its references to a record.
     * @return \Closure(list<Model>): array<string, string>
     *
     * @throws \LogicException When the column is not one of the model's references to a record.
     */
    public function withReference(string $model, \Closure $own, string $between, string $column): \Closure
    {
        $referredModel = self::referredModel($model, $column);

        return function (array $records) use ($own, $between, $column, $referredModel): array {
            /** @var list<Model> $records */
            $names = $this->namesByRowKey($referredModel, self::keysIn($records, $column));
            $named = [];
            foreach ($records as $record) {
                /** @var T $record */
                $one = $own($record);
                $one = $one === '' ? null : $one;
                $two = $names[$record->getAttribute($column)] ?? null;
                $name = $one !== null && $two !== null ? $one.$between.$two : ($one ?? $two);
                if ($name !== null) {
                    $named[(string) $record->getAttribute('public_id')] = $name;
                }
            }

            return $named;
        };
    }

    /**
     * A part's reader that names each record by the record two steps away, for a row whose own parent is named
     * through its parent in turn: a tax on an invoice line by the line's invoice, a correction to a paid period
     * by the period's membership. The rows between are read in one statement, and the record they refer to is
     * named by its type's own registration.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model named.
     * @param  string  $column  Its column that refers to the row between, one of its references to a record.
     * @param  string  $next  The column of the row between that refers to the record named.
     * @return \Closure(list<Model>): array<string, string>
     *
     * @throws \LogicException When a column is not one of its model's references to a record.
     */
    public function byWayOf(string $model, string $column, string $next): \Closure
    {
        $between = self::referredModel($model, $column);
        self::referredModel($between, $next);

        return function (array $records) use ($column, $next, $between): array {
            /** @var list<Model> $records */
            $rows = $this->rows($between, self::keysIn($records, $column));
            $names = $this->namesByColumn($between, $next, self::keysIn($rows, $next));
            $byKey = [];
            foreach ($rows as $row) {
                $name = $names[$row->getAttribute($next)] ?? null;
                if ($name !== null) {
                    $byKey[(int) $row->getKey()] = $name;
                }
            }
            $named = [];
            foreach ($records as $record) {
                $name = $byKey[$record->getAttribute($column)] ?? null;
                if ($name !== null) {
                    $named[(string) $record->getAttribute('public_id')] = $name;
                }
            }

            return $named;
        };
    }

    /**
     * A day in the words a name in the trail gives it: `3 Dec 2026`.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public static function dayWords(string $day): string
    {
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $moment === false ? $day : $moment->format('j M Y');
    }

    /**
     * The names of the records one column of a model refers to, by their row keys, as {@see namesByRowKey()}
     * names them: a link's record by the column of its type.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model whose column it is.
     * @param  string  $column  The column, one of its references to a record.
     * @param  list<int>  $rowKeys  The row keys the column holds.
     * @return array<int, string> Each name by its row key.
     *
     * @throws \LogicException When the column is not one of the model's references to a record.
     */
    public function namesByColumn(string $model, string $column, array $rowKeys): array
    {
        return $this->namesByRowKey(self::referredModel($model, $column), $rowKeys);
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
     * Whether a type of record is registered to be named through its parent.
     *
     * @param  string  $recordType  The type, as the trail names it.
     */
    public function namedThroughParent(string $recordType): bool
    {
        return isset($this->types[$recordType]) && $this->types[$recordType][2];
    }

    /**
     * The names of records of a type named by its own name or its part's, by their public ids.
     *
     * @param  string  $type  The type, as the trail names it, registered.
     * @param  list<Model&AuditedRecord>  $records  Its records found.
     * @return array<string, string>
     */
    private function namesOf(string $type, array $records): array
    {
        $reader = $this->types[$type][1];
        if ($reader !== null) {
            return $reader($records);
        }
        $names = [];
        foreach ($records as $record) {
            /** @var Model&AuditedRecord&Referable $record */
            $names[$record->referenceId()->value] = $record->referenceName();
        }

        return $names;
    }

    /**
     * The record each row belongs to, read in one statement and named by its type's own registration.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The rows' model, which declares its parent.
     * @param  list<Model&AuditedRecord>  $records  The rows found.
     * @return array<string, RecordParent> Each row's parent by the row's public id; a row that refers to none is left out.
     *
     * @throws \LogicException When the parent column is not one of the model's references to a record.
     */
    private function parentsOf(string $model, array $records): array
    {
        $column = (string) $model::auditParent();
        $parentModel = self::referredModel($model, $column);
        $keys = [];
        foreach ($records as $record) {
            $key = $record->getAttribute($column);
            if (is_int($key)) {
                $keys[$key] = true;
            }
        }
        $parentType = self::typeOf($parentModel);
        $rows = $this->rows($parentModel, array_keys($keys));
        $names = isset($this->types[$parentType]) && ! $this->types[$parentType][2] ? $this->namesOf($parentType, $rows) : [];
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[(int) $row->getKey()] = (string) $row->getAttribute('public_id');
        }
        $parents = [];
        foreach ($records as $record) {
            $key = $record->getAttribute($column);
            if (is_int($key) && isset($byKey[$key])) {
                $parents[(string) $record->getAttribute('public_id')] = new RecordParent($parentType, $byKey[$key], $names[$byKey[$key]] ?? null);
            }
        }

        return $parents;
    }

    /**
     * The row keys a column of some records holds, each once; a record whose column is empty is passed over.
     *
     * @param  list<Model>  $records  The records.
     * @param  string  $column  The column.
     * @return list<int>
     */
    private static function keysIn(array $records, string $column): array
    {
        $keys = [];
        foreach ($records as $record) {
            $key = $record->getAttribute($column);
            if (is_int($key)) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * Rows of a model by their row keys, in one statement.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model.
     * @param  list<int>  $rowKeys  The row keys.
     * @return list<Model&AuditedRecord>
     */
    private function rows(string $model, array $rowKeys): array
    {
        if ($rowKeys === []) {
            return [];
        }
        $query = $model::query();

        /** @var list<Model&AuditedRecord> */
        return array_values($query->whereIn($query->getModel()->getKeyName(), array_values(array_unique($rowKeys)))->get()->all());
    }

    /**
     * The model a column of a model refers to.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model whose column it is.
     * @param  string  $column  The column.
     * @return class-string<Model&AuditedRecord>
     *
     * @throws \LogicException When the column is not one of the model's references to a record, or is not
     *                         of the ordinary class, since a name is shown to whoever reads the trail.
     */
    private static function referredModel(string $model, string $column): string
    {
        $referred = $model::auditReferences()[$column]->record ?? null;
        if ($referred === null) {
            throw new \LogicException("The column {$column} of {$model} is not one of its references to a record.");
        }
        if (($model::auditColumnClasses()[$column] ?? null) !== AuditClass::Ordinary) {
            throw new \LogicException("The column {$column} of {$model} is not of the ordinary class, so no name is read through it.");
        }

        return $referred;
    }

    /**
     * The type a model's records are named by in the trail.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model.
     */
    private static function typeOf(string $model): string
    {
        return (new \ReflectionClass($model))->newInstanceWithoutConstructor()->getAuditRecordType();
    }

    /**
     * Register one model under its type.
     *
     * @param  class-string<Model&AuditedRecord>  $model  The model.
     * @param  ?\Closure(list<Model>): array<string, string>  $names  Its part's reader; null where it is referable or named through its parent.
     * @param  bool  $throughParent  Whether it is named through its parent.
     *
     * @throws \LogicException When its type is registered already.
     */
    private function register(string $model, ?\Closure $names, bool $throughParent): void
    {
        $type = self::typeOf($model);
        if (isset($this->types[$type])) {
            throw new \LogicException("The record type {$type} is registered twice for its name.");
        }
        $this->types[$type] = [$model, $names, $throughParent];
    }
}
