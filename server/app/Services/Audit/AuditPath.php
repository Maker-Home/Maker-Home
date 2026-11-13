<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\ActorContext;
use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\AuditEntryKind;
use App\Enums\WorkingTable;
use App\Enums\WriteVerb;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\Audit\AuditValue;
use App\Support\Audit\PendingChange;
use App\Support\Audit\PendingEntry;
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
 * no declared audit class, and a change of the public id. It then opens the guard for the one statement
 * the save sends, and after it, holds an entry on the connection with each field's change: every column
 * for a record made or removed, only the columns written for one changed, never the row key. A save
 * that changes nothing holds no entry. Every field is named by the camelCase of its column, the name
 * the API gives it (`secret_hash` is `secretHash`). A column that refers to another row is kept as the
 * referred record's public id, never as a row key ({@see AuditReference}). The entries are written at commit by {@see AuditChainWriter}, so a
 * rolled-back change leaves none.
 *
 * It also removes the values kept apart from a record's entries (AUD-8), which is itself recorded.
 */
final readonly class AuditPath
{
    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  ClockInterface  $clock  When.
     * @param  ConnectionResolverInterface  $connections  The database, for removing kept-apart values.
     */
    public function __construct(
        private ActorContext $actors,
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Run one save or delete of a record model and hold its entry.
     *
     * @param  Model  $model  The record, which implements {@see AuditedRecord}.
     * @param  AuditAction  $action  Created, Updated or Deleted.
     * @param  Closure(): bool  $write  Eloquent's own write, which sends one statement.
     * @return bool What Eloquent's write returned: false when a model event cancelled it.
     *
     * @throws AuditPathViolation When the write cannot be recorded.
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
        if ($action === AuditAction::Updated && $model->isDirty('public_id')) {
            throw new AuditPathViolation('A record keeps the public id it was made with.');
        }

        $verb = match ($action) {
            AuditAction::Created => WriteVerb::Insert,
            AuditAction::Updated => WriteVerb::Update,
            default => WriteVerb::Delete,
        };
        if ($connection->writeGuard()->forRecordWrite($table, $verb, $write) === false) {
            return false;
        }

        $attributes = $model->getAttributes();
        $changes = [];
        $fields = match ($action) {
            AuditAction::Created => array_keys($attributes),
            AuditAction::Updated => array_keys($model->getDirty()),
            default => array_keys($original),
        };
        foreach ($fields as $field) {
            if ($field === $keyName) {
                continue;
            }
            // Every column was checked before the write; one a model event added after is kept as a secret.
            $class = $classes[$field] ?? AuditClass::Secret;
            $before = $action === AuditAction::Created ? null : AuditValue::of($original[$field] ?? null);
            $after = $action === AuditAction::Deleted ? null : AuditValue::of($attributes[$field] ?? null);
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
            return true;
        }

        $source = $action === AuditAction::Deleted ? $original : $attributes;
        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryKind::Change,
            $action,
            $actor,
            $this->now(),
            $record->auditRecordKind(),
            (string) AuditValue::of($source['public_id'] ?? null),
            $table,
            $changes,
        ));

        return true;
    }

    /**
     * Remove the values kept apart from every entry of one record (AUD-8, SEC-5). The entries stay and
     * their chain is unbroken, since no kept-apart value is in a fingerprint. The removal is itself an
     * entry on the record, naming the fields, and is written at commit like any other.
     *
     * @param  string  $recordKind  The kind of record.
     * @param  string  $recordPublicId  The record's public id.
     * @return int How many kept-apart values were removed; none, and no entry, when it had none.
     *
     * @throws AuditPathViolation Outside a transaction or with nobody acting.
     */
    public function removeSensitiveValues(string $recordKind, string $recordPublicId): int
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof AuditedConnection) {
            throw new AuditPathViolation('The audit trail is kept only on the guarded connection.');
        }
        $actor = $this->requireContext($connection);

        $recordTable = $connection->table(WriteGuard::AUDIT_ENTRIES)
            ->where('record_kind', $recordKind)->where('record_public_id', $recordPublicId)
            ->orderByDesc('sequence')->value('record_table');
        if (! is_string($recordTable)) {
            return 0;
        }
        $values = $connection->table(WriteGuard::AUDIT_SENSITIVE_VALUES)
            ->where('record_kind', $recordKind)->where('record_public_id', $recordPublicId);
        /** @var list<string> $fields */
        $fields = (clone $values)->distinct()->orderBy('field')->pluck('field')->all();
        $removed = $connection->writeGuard()->asAuditTrail(static fn (): int => $values->delete());
        if ($removed === 0) {
            return 0;
        }

        $connection->holdAuditEntry(new PendingEntry(
            AuditEntryKind::Change,
            AuditAction::SensitiveValuesRemoved,
            $actor,
            $this->now(),
            $recordKind,
            $recordPublicId,
            $recordTable,
            array_map(static fn (string $field): PendingChange => new PendingChange($field, AuditClass::Sensitive, false, null, false, null), $fields),
        ));

        return $removed;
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
