<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\ActorContext;
use App\Contracts\AuditedRecord;
use App\Contracts\AuditedTogether;
use App\Contracts\NamedLock;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\AuditEntryType;
use App\Enums\WorkingTable;
use App\Enums\WriteVerb;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\Audit\AuditValue;
use App\Support\Audit\DeleteGuards;
use App\Support\Audit\PendingChange;
use App\Support\Audit\PendingEntry;
use App\Support\Audit\RecordGone;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

/**
 * The one audit path (docs/design.md AUD-1, AUD-9; docs/codingStandards.md, Answers, failures and
 * guards): every save and delete of a record model comes through here, from the
 * {@see Audited} trait.
 *
 * Before the write it refuses, by throwing, a write outside a transaction, a write with nobody acting,
 * a model whose table is a working table or the trail's own, a model without a public id, a column with
 * no declared audit class, an update or delete of a model loaded without its public id, and a change of
 * the public id or the row key, and a value to be written or stored before that has no form in the trail
 * (a raw expression, a stream). For an update or a delete it reads the stored row by its key, locked
 * until the transaction ends (FOR NO KEY UPDATE for an update, which writes no key column and so does
 * not wait on a row being inserted that refers to this one; FOR UPDATE for a delete), and takes every
 * value before from it: what the database holds, never what
 * the model held when it was loaded, which another caller may since have changed. A row no longer stored
 * is {@see RecordGone}, and nothing is written. A delete then asks its type's guards, under that lock
 * ({@see DeleteGuards}). It then opens the guard for the one statement the save
 * sends, and after it, holds an entry on the connection with each field's change: every column for a
 * record made, every stored column for one removed, only the columns written that the write really
 * changed for one updated, never the row key. A save that changes nothing holds no entry. When the
 * statement was sent but the save then failed or was cancelled, or its entry could not be made, so no
 * entry is held, the connection is told, and the transaction cannot commit at that level. Every field is named by the camelCase of its column, the name
 * the API gives it (`secret_hash` is `secretHash`). A column that refers to another row is kept as the
 * referred record's public id, never as a row key ({@see AuditReference}). The entries are written at commit by {@see AuditChainWriter}, so a
 * rolled-back change leaves none.
 *
 * It also removes the values kept apart from a record's entries (AUD-8), which is itself recorded,
 * records a sensitive reading of a record (AUD-2), records an export (AUD-2, REP-7): personal data
 * sent out of the system, with what was sent and where, as the one record that it left, and records where
 * something of a record was sent and how it was answered, never what was sent ({@see recordSent()}).
 */
final readonly class AuditPath
{
    /** How long a removal of kept-apart values waits for one being encrypted again, in seconds. */
    public const int KEPT_APART_LOCK_WAIT_SECONDS = 30;

    /** The type of record of a database migration's own entry, which names what it renamed. */
    public const string DATABASE_MIGRATION = 'databaseMigration';

    /**
     * The type of record of a read of who is in the building (HW-10, SEC-67), which is no record of its
     * own: the entry names it by this word, as its id too, and has no public id.
     */
    public const string BUILDING_ROSTER = 'buildingRoster';

    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  ClockInterface  $clock  When.
     * @param  ConnectionResolverInterface  $connections  The database, for removing kept-apart values.
     * @param  NamedLock  $locks  The lock on one record's kept-apart values, which their removal and their encryption again both take.
     * @param  DeleteGuards  $deleteGuards  What must hold before a record of a type is deleted.
     * @param  MigrationWindow  $migrations  Whether a database migration runs now, which alone records a rename.
     * @param  RequestReach  $reach  How the request reached its records, which each change entry and each recorded reading names.
     */
    public function __construct(
        private ActorContext $actors,
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private DeleteGuards $deleteGuards,
        private MigrationWindow $migrations,
        private RequestReach $reach,
    ) {}

    /**
     * The name of the lock on one record's kept-apart values (AUD-8, SEC-64): their removal takes it
     * before it reads them, and so does each encryption again of one of them, which takes the value's row
     * out and puts it back. So a removal never runs between the two and misses the value put back.
     *
     * @param  string  $recordType  The type of record.
     * @param  string  $recordPublicId  The record's public id.
     */
    public static function keptApartValuesLock(string $recordType, string $recordPublicId): string
    {
        return 'audit.keptApartValues.'.$recordType.'.'.$recordPublicId;
    }

    /**
     * Run one save or delete of a record model and hold its entry.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}.
     * @param  AuditAction  $action  Created, Updated or Deleted.
     * @param  Closure(): bool  $write  Eloquent's own write, which sends one statement.
     * @return bool What Eloquent's write returned: false when a model event cancelled it.
     *
     * @throws AuditPathViolation When the write cannot be recorded.
     * @throws RecordGone When the row to update or delete is no longer stored.
     */
    public function write(Model $model, AuditAction $action, Closure $write): bool
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $table = $this->tableOf($model);
        $classes = $record::auditClasses();
        $references = $record::auditReferences();
        $keyName = $model->getKeyName();
        /** @var array<string, mixed> $original */
        $original = $model->getRawOriginal();

        if ($action !== AuditAction::Deleted) {
            // The save adds the public id and the timestamps itself, so they are checked here too.
            $written = array_keys($model->getAttributes());
            if ($action === AuditAction::Created) {
                $written[] = 'public_id';
                $written[] = $model->usesTimestamps() ? $model->getCreatedAtColumn() : null;
            }
            $written[] = $model->usesTimestamps() ? $model->getUpdatedAtColumn() : null;
            $written = array_filter($written, 'is_string');
            $undeclared = array_diff($written, array_keys($classes), [$keyName]);
            if ($undeclared !== []) {
                throw new AuditPathViolation($model::class.' declares no audit class for '.implode(', ', $undeclared).' (AUD-9).');
            }
            $unreferenced = array_diff(array_filter($written, self::looksLikeAReference(...)), array_keys($references), [$keyName]);
            if ($unreferenced !== []) {
                throw new AuditPathViolation($model::class.' declares no reference for '.implode(', ', $unreferenced).': a row key never enters the trail (SEC-10).');
            }
        }
        $stored = null;
        if ($action !== AuditAction::Created) {
            $publicId = $original['public_id'] ?? null;
            if (! is_string($publicId) || $publicId === '') {
                throw new AuditPathViolation($model::class.' was loaded without its public id, so its entry could not name the record.');
            }
            if ($action === AuditAction::Updated && $model->isDirty('public_id')) {
                throw new AuditPathViolation('A record keeps the public id it was made with.');
            }
            if ($action === AuditAction::Updated && $model->isDirty($keyName)) {
                throw new AuditPathViolation('A record keeps the row key it was made with.');
            }
            $key = $original[$keyName] ?? null;
            if (! is_int($key) && ! is_string($key)) {
                throw new AuditPathViolation($model::class.' was loaded without its row key, so the stored row cannot be read.');
            }
            $stored = $this->lockedRow($connection, $table, $keyName, $key, $action);
            if ($action === AuditAction::Deleted) {
                $this->deleteGuards->check($model);
            }
        }
        $this->refuseValuesWithNoStoredForm($model, $action, $stored);

        $verb = match ($action) {
            AuditAction::Created => WriteVerb::Insert,
            AuditAction::Updated => WriteVerb::Update,
            default => WriteVerb::Delete,
        };
        $spent = false;
        try {
            $wrote = $connection->writeGuard()->forRecordWrite($table, $verb, $write, $spent);
        } catch (\Throwable $failure) {
            if ($spent) {
                $connection->markUnrecordedWrite();
            }

            throw $failure;
        }
        if ($wrote === false) {
            if ($spent) {
                $connection->markUnrecordedWrite();
            }

            return false;
        }

        try {
            $entry = $this->entryOf($model, $record, $action, $actor, $connection, $table, $stored);
        } catch (\Throwable $failure) {
            // The statement was sent, so a change with no entry must not commit.
            if ($spent) {
                $connection->markUnrecordedWrite();
            }

            throw $failure;
        }
        if ($entry !== null) {
            $connection->holdAuditEntry($entry);
        }

        return true;
    }

    /**
     * The entry of a write whose statement was sent, with each field's change; null when it changed
     * nothing.
     *
     * @param  Model  $model  The record.
     * @param  AuditedRecord  $record  The same record, as a record.
     * @param  AuditAction  $action  Created, Updated or Deleted.
     * @param  Actor  $actor  Who acted.
     * @param  AuditedConnection  $connection  The connection, inside the transaction.
     * @param  string  $table  The record's table.
     * @param  ?array<string, mixed>  $stored  The row as stored before an update or a delete.
     *
     * @throws \InvalidArgumentException When a value has no stored form.
     */
    private function entryOf(Model $model, AuditedRecord $record, AuditAction $action, Actor $actor, AuditedConnection $connection, string $table, ?array $stored): ?PendingEntry
    {
        $classes = $record::auditClasses();
        $references = $record::auditReferences();
        $keyName = $model->getKeyName();
        $attributes = $model->getAttributes();
        $fields = match ($action) {
            AuditAction::Created => array_keys($attributes),
            AuditAction::Updated => array_keys($model->getDirty()),
            default => array_keys($stored ?? []),
        };
        $changes = [];
        foreach ($fields as $field) {
            if ($field === $keyName) {
                continue;
            }
            // Every column was checked before the write; one a model event added after is kept as a secret.
            $class = $classes[$field] ?? AuditClass::Secret;
            $before = $stored === null ? null : AuditValue::of($stored[$field] ?? null);
            $after = $action === AuditAction::Deleted ? null : AuditValue::of($attributes[$field] ?? null);
            if ($action === AuditAction::Updated && $before === $after) {
                continue;
            }
            if ($class === AuditClass::Secret && $action !== AuditAction::Updated && ($before ?? $after) === null) {
                continue;
            }
            $hasBefore = $action !== AuditAction::Created;
            $hasAfter = $action !== AuditAction::Deleted;
            if (isset($references[$field])) {
                $changes[] = $this->referenceChange($connection, $field, $class, $references[$field], $hasBefore, $before, $hasAfter, $after);

                continue;
            }
            $changes[] = new PendingChange(Str::camel($field), $class, $hasBefore, $before, $hasAfter, $after);
        }
        if ($changes === []) {
            return null;
        }
        $reached = self::facts($this->reach->factsFor($actor));
        if ($action === AuditAction::Updated) {
            $written = array_map(static fn (PendingChange $change): string => $change->field, $changes);
            // A column written with another is named wherever that one changed, unchanged or not, where the
            // record has it.
            $together = $record instanceof AuditedTogether ? $record::auditWrittenTogether() : [];
            foreach ($together as $column => $with) {
                if (! in_array(Str::camel($column), $written, true)) {
                    continue;
                }
                foreach ($with as $field) {
                    if (array_key_exists($field, $attributes) && ! in_array(Str::camel($field), $written, true)) {
                        $value = AuditValue::of($attributes[$field]);
                        $changes[] = new PendingChange(Str::camel($field), $classes[$field] ?? AuditClass::Secret, true, $value, true, $value);
                        $written[] = Str::camel($field);
                    }
                }
            }
            // An update names the record by its naming columns too, unchanged as they are (AUD-7).
            foreach ($record::auditNamingFields() as $field) {
                if (! in_array(Str::camel($field), $written, true)) {
                    $value = AuditValue::of($attributes[$field] ?? null);
                    $changes[] = new PendingChange(Str::camel($field), $classes[$field] ?? AuditClass::Secret, true, $value, true, $value);
                }
            }
        }

        return new PendingEntry(
            AuditEntryType::Change,
            $action,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            (string) AuditValue::of(($stored ?? $attributes)['public_id'] ?? null),
            $table,
            [...$changes, ...$reached],
        );
    }

    /**
     * Record that some fields of a record were set to the values they already held (AUD-1): an entry of
     * the type `change` and the action `updated`, by whoever is acting, naming each field with its stored
     * value before and after, the same, and how the request was reached ({@see RequestReach}). A set that
     * changes nothing otherwise writes no entry; this is for a set whose being made is itself the fact,
     * as an instructor confirming a value on record is. The values are read from the stored row, never
     * from the model. It is written at commit like any other entry.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}, saved.
     * @param  list<string>  $columns  The columns set, each declared.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, for a model that is not a record, or for a column it does not declare.
     */
    public function recordUnchanged(Model $model, array $columns): void
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $publicId = $model->getAttribute('public_id');
        if (! is_string($publicId) || $publicId === '') {
            throw new AuditPathViolation($model::class.' was set without its public id, so its entry could not name the record.');
        }
        $classes = $record::auditClasses();
        $key = $model->getKey();
        if (! is_int($key) && ! is_string($key)) {
            throw new AuditPathViolation($model::class.' was set without its row key, so the stored row cannot be read.');
        }
        $stored = $this->lockedRow($connection, $this->tableOf($model), $model->getKeyName(), $key, AuditAction::Updated);
        $changes = [];
        foreach ($columns as $column) {
            if (! isset($classes[$column])) {
                throw new AuditPathViolation($model::class.' declares no audit class for '.$column.' (AUD-9).');
            }
            $value = AuditValue::of($stored[$column] ?? null);
            $changes[] = new PendingChange(Str::camel($column), $classes[$column], true, $value, true, $value);
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::Updated,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            $publicId,
            $this->tableOf($model),
            [...$changes, ...self::facts($this->reach->factsFor($actor))],
        ));
    }

    /**
     * Facts as an entry carries them: each a field with no value before.
     *
     * @param  array<string, string>  $facts  The facts, by camelCase name.
     * @return list<PendingChange>
     */
    private static function facts(array $facts): array
    {
        return array_map(static fn (string $name, string $value): PendingChange => new PendingChange($name, AuditClass::Ordinary, false, null, true, $value), array_keys($facts), array_values($facts));
    }

    /**
     * Refuse, before any statement is sent, a write whose entry could not be made: a value to be
     * written, or a value stored before, that has no form in the trail, such as a raw expression or a
     * stream.
     *
     * @param  Model  $model  The record.
     * @param  AuditAction  $action  Created, Updated or Deleted.
     * @param  ?array<string, mixed>  $stored  The row as stored before an update or a delete.
     *
     * @throws AuditPathViolation When a value has no stored form.
     */
    private function refuseValuesWithNoStoredForm(Model $model, AuditAction $action, ?array $stored): void
    {
        $values = match ($action) {
            AuditAction::Created => $model->getAttributes(),
            AuditAction::Updated => [...array_intersect_key($stored ?? [], $model->getDirty()), ...$model->getDirty()],
            default => $stored ?? [],
        };
        foreach ($values as $field => $value) {
            try {
                AuditValue::of($value);
            } catch (\InvalidArgumentException $refused) {
                throw new AuditPathViolation($model::class." cannot record {$field}: {$refused->getMessage()} Nothing was written.", previous: $refused);
            }
        }
    }

    /**
     * Remove the values kept apart from every entry of one record (AUD-8, SEC-5). The entries stay and
     * their chain is unbroken, since no kept-apart value is in a fingerprint. The removal is itself an
     * entry on the record, naming the fields, and is written at commit like any other. It takes the lock
     * on the record's kept-apart values first ({@see keptApartValuesLock()}), so a value being encrypted
     * again is removed as it is put back, never skipped. A caller removing the values of several records in
     * one transaction removes them in the order of their locks' names, as the re-encryption takes a
     * batch's, so neither holds a lock the other waits for.
     *
     * @param  string  $recordType  The type of record.
     * @param  string  $recordPublicId  The record's public id.
     * @return int How many kept-apart values were removed; none, and no entry, when it had none.
     *
     * @throws AuditPathViolation Outside a transaction or with nobody acting.
     * @throws \RuntimeException When the lock is not taken in the time a removal waits for it.
     */
    public function removeSensitiveValues(string $recordType, string $recordPublicId): int
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('The audit trail is kept only on the guarded connection.');
        }
        $actor = $this->requireContext($connection);
        if (! $this->locks->takeForTransaction(self::keptApartValuesLock($recordType, $recordPublicId), self::KEPT_APART_LOCK_WAIT_SECONDS, $connection)) {
            throw new \RuntimeException('The kept-apart values of the record are being encrypted again for longer than a removal waits. Nothing was removed; try again.');
        }

        $recordTable = $connection->table(WriteGuard::AUDIT_ENTRIES)
            ->where('record_type', $recordType)->where('record_public_id', $recordPublicId)
            ->orderByDesc('sequence')->value('record_table');
        if (! is_string($recordTable)) {
            return 0;
        }
        // The entry names exactly the fields of the rows the one statement removed.
        $removedRows = $connection->writeGuard()->asAuditTrail(static fn (): array => $connection->select(
            'DELETE FROM '.WriteGuard::AUDIT_SENSITIVE_VALUES.' WHERE record_type = ? AND record_public_id = ? RETURNING field',
            [$recordType, $recordPublicId],
            false,
        ));
        if ($removedRows === []) {
            return 0;
        }
        $fields = [];
        foreach ($removedRows as $row) {
            /** @var object{field: string} $row */
            $fields[$row->field] = true;
        }
        $fields = array_keys($fields);
        sort($fields);

        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::SensitiveValuesRemoved,
            $actor,
            $this->now(),
            $recordType,
            $recordPublicId,
            $recordTable,
            array_map(static fn (string $field): PendingChange => new PendingChange($field, AuditClass::Sensitive, false, null, false, null), $fields),
        ));

        return count($removedRows);
    }

    /**
     * Remove one value kept apart from an entry, by its id: for a value that no key decrypts, which is
     * mended no other way (SEC-64). The entry stays and its chain is unbroken, as for
     * {@see removeSensitiveValues()}, and the removal is itself an entry on the record, naming the field.
     * It takes the lock on the record's kept-apart values first.
     *
     * @param  string  $valueId  The value's public id, as its entry holds it.
     * @return bool Whether it was removed: false when there is no such value.
     *
     * @throws AuditPathViolation Outside a transaction or with nobody acting.
     * @throws \RuntimeException When the lock is not taken in the time a removal waits for it.
     * @throws \LogicException When no entry names the value's record.
     */
    public function removeSensitiveValue(string $valueId): bool
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('The audit trail is kept only on the guarded connection.');
        }
        $actor = $this->requireContext($connection);
        /** @var ?object{record_type: string, record_public_id: string} $named */
        $named = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)->where('public_id', $valueId)->first(['record_type', 'record_public_id']);
        if ($named === null) {
            return false;
        }
        if (! $this->locks->takeForTransaction(self::keptApartValuesLock($named->record_type, $named->record_public_id), self::KEPT_APART_LOCK_WAIT_SECONDS, $connection)) {
            throw new \RuntimeException('The kept-apart values of the record are being encrypted again for longer than a removal waits. Nothing was removed; try again.');
        }
        $recordTable = $connection->table(WriteGuard::AUDIT_ENTRIES)
            ->where('record_type', $named->record_type)->where('record_public_id', $named->record_public_id)
            ->orderByDesc('sequence')->value('record_table');
        if (! is_string($recordTable)) {
            throw new \LogicException('A kept-apart value whose record no entry names cannot be removed with an entry. Nothing was removed.');
        }
        $removed = $connection->writeGuard()->asAuditTrail(static fn (): array => $connection->select(
            'DELETE FROM '.WriteGuard::AUDIT_SENSITIVE_VALUES.' WHERE public_id = ? RETURNING field',
            [$valueId],
            false,
        ));
        if ($removed === []) {
            return false;
        }
        /** @var object{field: string} $row */
        $row = $removed[0];
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::SensitiveValuesRemoved,
            $actor,
            $this->now(),
            $named->record_type,
            $named->record_public_id,
            $recordTable,
            [new PendingChange($row->field, AuditClass::Sensitive, false, null, false, null)],
        ));

        return true;
    }

    /**
     * Record that a record was read where its reading is recorded (AUD-2), such as an admin opening
     * another person's record: an entry of the type `sensitiveRead`, by whoever is acting, naming the
     * record and no field or value, and, as ordinary facts beside it, what else the caller names, such as
     * the includes given with it (R579), and how the request reached the record ({@see RequestReach}). It
     * is written at commit like any other entry, so a read whose call is refused or fails records nothing.
     *
     * @param  Model  $model  The record read, which implements {@see AuditedRecord}.
     * @param  array<string, string>  $facts  Other facts of the reading, by camelCase name; none by default.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, or for a model that is not a record.
     */
    public function recordSensitiveRead(Model $model, array $facts = []): void
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $publicId = $model->getAttribute('public_id');
        if (! is_string($publicId) || $publicId === '') {
            throw new AuditPathViolation($model::class.' was read without its public id, so its entry could not name the record.');
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::SensitiveRead,
            AuditAction::Read,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            $publicId,
            $this->tableOf($model),
            self::facts([...$facts, ...$this->reach->factsFor($actor)]),
        ));
    }

    /**
     * Record that a file attached to a record was set or replaced, on the record itself (AUD-1): an entry
     * of the type `change` and the action `updated`, by whoever is acting, naming the record, the field the
     * file stands for with the stored file's id before and after, and, as ordinary facts beside it, what
     * else the caller names, such as the person it was for. It is for a record kept as it was written,
     * whose row does not change when a file of it does. It is written at commit like any other entry, so a
     * change that rolls back records nothing.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}.
     * @param  string  $field  The field the file stands for, camelCase.
     * @param  ?string  $before  The id of the stored file it had; null for none.
     * @param  string  $after  The id of the stored file it has now.
     * @param  array<string, string>  $facts  Other facts of the change, by camelCase name.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, or for a model that is not a record.
     */
    public function recordFileSet(Model $model, string $field, ?string $before, string $after, array $facts = []): void
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $publicId = $model->getAttribute('public_id');
        if (! is_string($publicId) || $publicId === '') {
            throw new AuditPathViolation($model::class.' was changed without its public id, so its entry could not name the record.');
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::Updated,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            $publicId,
            $this->tableOf($model),
            [
                new PendingChange($field, AuditClass::Ordinary, $before !== null, $before, true, $after),
                ...self::facts([...$facts, ...$this->reach->factsFor($actor)]),
            ],
        ));
    }

    /**
     * Record that something of a record was sent to an address and how the address answered, on the record
     * itself (AUD-1): an entry of the type `change` and the action `updated`, by whoever is acting, naming the
     * record and, as ordinary facts beside it, the address it went to and what else the caller names, such
     * as whether it was taken and why not. It never holds what was sent. It is for a send made after the
     * record's own change committed, as the send of a key to its hardware is (HW-4), so it is written at the
     * commit of the transaction the caller opens for it.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}.
     * @param  string  $sentTo  The address it went to.
     * @param  array<string, string|int|bool|null>  $facts  Other facts of the send, by camelCase name.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, or for a model that is not a record.
     */
    public function recordSent(Model $model, string $sentTo, array $facts = []): void
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $publicId = $model->getAttribute('public_id');
        if (! is_string($publicId) || $publicId === '') {
            throw new AuditPathViolation($model::class.' was sent without its public id, so its entry could not name the record.');
        }
        $changes = [];
        foreach (['sentTo' => $sentTo, ...$facts] as $name => $value) {
            $changes[] = new PendingChange($name, AuditClass::Ordinary, false, null, true, $value);
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::Updated,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            $publicId,
            $this->tableOf($model),
            $changes,
        ));
    }

    /**
     * Record that personal data left the system (AUD-2, REP-7): an entry of the type
     * `sensitiveRead` and the action `exported`, by whoever is acting, naming the record it was sent
     * through or about (a report's export, an integration key) and, as ordinary facts beside it,
     * what was sent and where: how many people it held, the address it went to, and what else the caller
     * names. Each fact is written as a field with no value before, which is how an entry carries a value.
     * It is written at commit like any other entry, so an export whose transaction rolls back records
     * nothing; an export is recorded in the transaction that records it as sent.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}.
     * @param  int  $peopleCount  How many people's data it held.
     * @param  string  $sentTo  The address it went to.
     * @param  array<string, string|int|null>  $facts  Other facts of the export, by camelCase name.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, or for a model that is not a record.
     */
    public function recordExport(Model $model, int $peopleCount, string $sentTo, array $facts = []): void
    {
        $record = $this->recordOf($model);
        $connection = $this->connectionOf($model);
        $actor = $this->requireContext($connection);
        $publicId = $model->getAttribute('public_id');
        if (! is_string($publicId) || $publicId === '') {
            throw new AuditPathViolation($model::class.' was read without its public id, so its entry could not name the record.');
        }
        $changes = [];
        foreach (['peopleCount' => $peopleCount, 'sentTo' => $sentTo, ...$facts] as $name => $value) {
            $changes[] = new PendingChange($name, AuditClass::Ordinary, false, null, true, $value);
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::SensitiveRead,
            AuditAction::Exported,
            $actor,
            $this->now(),
            $record->auditRecordType(),
            $publicId,
            $this->tableOf($model),
            $changes,
        ));
    }

    /**
     * Record a read of who is in the building (SEC-67, AUD-1): an entry of the type `sensitiveRead` and the
     * action `read`, by whoever is acting, through whatever credential they called with, on the record type
     * {@see BUILDING_ROSTER}, holding as ordinary facts how many people were answered and, where the read
     * was kept to one area at the top, that area's id. It names nobody on the roster. It is written at
     * commit like any other entry, so a read whose call fails records nothing.
     *
     * @param  int  $peopleCount  How many people the answer held.
     * @param  ?string  $areaId  The area at the top the read was kept to; null for the whole building.
     *
     * @throws AuditPathViolation Outside a transaction, or with nobody acting.
     */
    public function recordRosterRead(int $peopleCount, ?string $areaId): void
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('The audit trail is kept only on the guarded connection.');
        }
        $actor = $this->requireContext($connection);
        $changes = [new PendingChange('peopleCount', AuditClass::Ordinary, false, null, true, $peopleCount)];
        if ($areaId !== null) {
            $changes[] = new PendingChange('areaId', AuditClass::Ordinary, false, null, true, $areaId);
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::SensitiveRead,
            AuditAction::Read,
            $actor,
            $this->now(),
            self::BUILDING_ROSTER,
            self::BUILDING_ROSTER,
            'access_records',
            $changes,
        ));
    }

    /**
     * Record that a database migration gave things other names (OPS-11, AUD-1): one entry of the type
     * `change` and the action `updated`, by whoever is acting (the system, with a cause that names the
     * migration), on the record type `databaseMigration` with the migration's name as its id, holding
     * each old name as the value before and its new name as the value after. Entries written before keep
     * the names they were written with, so this one entry is what ties the two names. It is written at
     * commit like any other entry, and only once: where the trail already holds the migration's entry,
     * nothing is held. Only a database migration renames, so it is refused unless one runs now and the
     * system is acting.
     *
     * @param  string  $databaseMigration  The migration's name, its file name without `.php`.
     * @param  array<string, array{0: string, 1: string}>  $renamed  Each rename, by a field naming what it is (`table.pages`), as its old name and its new.
     * @return bool Whether an entry was held: false where the migration's entry was written before.
     *
     * @throws AuditPathViolation Outside a transaction, with nobody acting, while no database migration
     *                            runs, or with anyone but the system acting.
     */
    public function recordRename(string $databaseMigration, array $renamed): bool
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('The audit trail is kept only on the guarded connection.');
        }
        $actor = $this->requireContext($connection);
        if (! $this->migrations->isOpen() || $actor->type !== ActorType::System) {
            throw new AuditPathViolation('A rename is recorded only by a database migration, as the system\'s doing (OPS-11).');
        }
        if ($connection->table(WriteGuard::AUDIT_ENTRIES)->where('record_type', self::DATABASE_MIGRATION)->where('record_public_id', $databaseMigration)->exists()) {
            return false;
        }
        $changes = [];
        foreach ($renamed as $field => [$old, $new]) {
            $changes[] = new PendingChange($field, AuditClass::Ordinary, true, $old, true, $new);
        }
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryType::Change,
            AuditAction::Updated,
            $actor,
            $this->now(),
            self::DATABASE_MIGRATION,
            $databaseMigration,
            'migrations',
            $changes,
        ));

        return true;
    }

    /**
     * The row an update or a delete is about to write, as stored, locked until the transaction ends: so
     * the values before are what the database holds, not what the model held when it was loaded, and no
     * other caller changes them before the write.
     *
     * @param  AuditedConnection  $connection  The connection, inside the transaction.
     * @param  string  $table  The record's table.
     * @param  string  $keyName  Its row key's column.
     * @param  int|string  $key  The row key, as the model was loaded with it.
     * @param  AuditAction  $action  Updated, locked FOR NO KEY UPDATE; or Deleted, locked FOR UPDATE.
     * @return array<string, mixed> Each column's stored value.
     *
     * @throws RecordGone When the row is no longer stored.
     */
    private function lockedRow(AuditedConnection $connection, string $table, string $keyName, int|string $key, AuditAction $action): array
    {
        // An update writes no key column (the row key and the public id are refused above), so it takes
        // the lock a plain UPDATE takes, which does not wait on a row being inserted that refers to it.
        $row = $connection->table($table)->where($keyName, $key)
            ->lock($action === AuditAction::Deleted ? true : 'for no key update')->first();
        if (! is_object($row)) {
            throw new RecordGone("The {$table} row to write is no longer stored: another caller removed it.");
        }

        return get_object_vars($row);
    }

    /**
     * A reference column's change as the trail keeps it: under the camelCase of its column, with the
     * referred records' public ids, or with no value when it is withheld or a referred row has no
     * public id. The lookup runs in the transaction that made the change, so it sees that change.
     *
     * @param  AuditedConnection  $connection  The connection, inside the transaction.
     * @param  string  $field  The column.
     * @param  AuditClass  $class  Its audit class.
     * @param  AuditReference  $reference  What it refers to.
     * @param  bool  $hasBefore  Whether there was a value before.
     * @param  string|int|bool|null  $before  The row key before.
     * @param  bool  $hasAfter  Whether there is a value after.
     * @param  string|int|bool|null  $after  The row key after.
     */
    private function referenceChange(AuditedConnection $connection, string $field, AuditClass $class, AuditReference $reference, bool $hasBefore, string|int|bool|null $before, bool $hasAfter, string|int|bool|null $after): PendingChange
    {
        $name = Str::camel($field);
        $withheld = new PendingChange($name, $class, false, null, false, null);
        if ($reference->record === null) {
            return $withheld;
        }
        $referred = new ($reference->record);
        $publicIds = [];
        foreach (['before' => $hasBefore ? $before : null, 'after' => $hasAfter ? $after : null] as $side => $key) {
            if ($key === null) {
                $publicIds[$side] = null;

                continue;
            }
            $publicId = $connection->table($referred->getTable())->where($referred->getKeyName(), $key)->value('public_id');
            if (! is_string($publicId)) {
                return $withheld;
            }
            $publicIds[$side] = $publicId;
        }

        return new PendingChange($name, $class, $hasBefore, $publicIds['before'], $hasAfter, $publicIds['after']);
    }

    /**
     * Whether a column is named as a reference to another table's row: `<thing>_id`, but `public_id`.
     *
     * @param  string  $column  The column.
     */
    private static function looksLikeAReference(string $column): bool
    {
        return str_ends_with($column, '_id') && $column !== 'public_id';
    }

    /**
     * The model as a record. A model that uses the Audited trait without implementing
     * {@see AuditedRecord} cannot be declared at all: the trait's methods carry `#[\Override]`, so PHP
     * refuses the class when it is loaded. The `instanceof` here only narrows the type.
     *
     * @param  Model  $model  The model.
     *
     * @throws AuditPathViolation When it does not use {@see HasPublicId}.
     */
    private function recordOf(Model $model): AuditedRecord
    {
        if (! $model instanceof AuditedRecord || ! in_array(HasPublicId::class, class_uses_recursive($model), true)) {
            throw new AuditPathViolation($model::class.' is a record and must use '.HasPublicId::class.'.');
        }

        return $model;
    }

    /**
     * The guarded connection a model is saved on.
     *
     * @param  Model  $model  The model.
     *
     * @throws AuditPathViolation When it is not a guarded connection.
     */
    private function connectionOf(Model $model): AuditedConnection
    {
        $connection = $model->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('A record is saved only on the guarded PostgreSQL connection.');
        }

        return $connection;
    }

    /**
     * Who is acting, after checking a transaction is open.
     *
     * @param  AuditedConnection  $connection  The connection written on.
     *
     * @throws AuditPathViolation Outside a transaction, or with nobody acting.
     */
    private function requireContext(AuditedConnection $connection): Actor
    {
        if ($connection->transactionLevel() === 0) {
            throw new AuditPathViolation('A record is written only inside a database transaction, so its entry commits with it.');
        }

        return $this->actors->current()
            ?? throw new AuditPathViolation('A record is written only with somebody known to be acting: set the actor context (AUD-1).');
    }

    /**
     * The model's table, unqualified.
     *
     * @param  Model  $model  The model.
     *
     * @throws AuditPathViolation When it is a working table or one of the trail's own.
     */
    private function tableOf(Model $model): string
    {
        $parts = explode('.', $model->getTable());
        $table = end($parts);
        if (WorkingTable::tryFrom($table) !== null || in_array($table, [WriteGuard::AUDIT_ENTRIES, WriteGuard::AUDIT_SENSITIVE_VALUES], true)) {
            throw new AuditPathViolation("{$table} is not a record table, so no audited model is kept in it.");
        }

        return $table;
    }

    /**
     * The time now.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
