<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\StatementKind;
use App\Enums\WorkingTable;
use App\Enums\WorkingTableWriter;
use App\Enums\WriteVerb;
use App\Support\Audit\RecordWriteRefused;
use App\Support\Audit\WriteTarget;
use Closure;

/**
 * The guard that makes the audit path the only way a record is written (docs/design.md AUD-1, D154).
 *
 * One guard belongs to each database connection, and the connection hands it the text of every
 * statement before the statement is sent, whichever way it was made: the query builder, an Eloquent
 * builder's mass update, `DB::statement()`, `DB::unprepared()`. A statement that only reads, controls a
 * transaction or changes the schema passes. A statement that writes passes only when every table it
 * writes may be written that way:
 *
 * - a record table (every table that is neither a working table nor the trail's own) only by the one
 *   statement an audited model's save or delete opened, for that table and that verb, and only as the
 *   only table the statement writes. The opening is used up by the first statement that matches it;
 * - a working table that the framework writes, always; one that this system writes, only while
 *   {@see WorkingStore} has it open;
 * - the trail's own tables only while the trail writes them, and then only by insert, or by delete of a
 *   kept-apart value (AUD-8);
 * - anything at all while a migration runs ({@see MigrationWindow}).
 *
 * A statement whose writes cannot be read from its text is refused outside a migration. A refusal is a
 * {@see RecordWriteRefused} thrown before the statement reaches the database.
 */
final class WriteGuard
{
    /** The table of the trail's entries. */
    public const string AUDIT_ENTRIES = 'audit_entries';

    /** The table of the values kept apart from the entries. */
    public const string AUDIT_SENSITIVE_VALUES = 'audit_sensitive_values';

    /** @var array<int, array{table: string, verb: WriteVerb, used: bool}> The openings of audited saves in progress, by number. */
    private array $openings = [];

    private int $nextOpening = 0;

    /** How deep the trail's own writing is. */
    private int $trailDepth = 0;

    /** @var array<string, int> The working tables the working store has open, and how deep. */
    private array $openWorkingTables = [];

    /**
     * @param  StatementClassifier  $classifier  Reads what a statement writes.
     * @param  MigrationWindow  $migrations  Whether a migration is running.
     */
    public function __construct(
        private readonly StatementClassifier $classifier,
        private readonly MigrationWindow $migrations,
    ) {}

    /**
     * Let a statement through, or refuse it.
     *
     * @param  string  $sql  The statement's text.
     *
     * @throws RecordWriteRefused When it would write a table it may not write that way.
     */
    public function check(string $sql): void
    {
        $found = $this->classifier->classify($sql);
        if ($found->kind !== StatementKind::Write && $found->kind !== StatementKind::Opaque) {
            return;
        }
        if ($this->migrations->isOpen()) {
            return;
        }
        if ($found->kind === StatementKind::Opaque) {
            throw new RecordWriteRefused('A statement whose writes cannot be read from its text (DO, CALL, EXECUTE, or one not recognised) runs only in a migration.');
        }

        $recordTargets = [];
        foreach ($found->targets as $target) {
            if ($target->table === self::AUDIT_ENTRIES || $target->table === self::AUDIT_SENSITIVE_VALUES) {
                $this->checkTrailWrite($target);

                continue;
            }
            $working = WorkingTable::tryFrom($target->table);
            if ($working === null) {
                $recordTargets[] = $target;
            } elseif ($working->writer() === WorkingTableWriter::Store && ! isset($this->openWorkingTables[$working->value])) {
                throw new RecordWriteRefused("The working table {$target->table} is written through the working store, and this write did not come through it.");
            }
        }
        if ($recordTargets === []) {
            return;
        }
        $target = $recordTargets[0];
        if (count($found->targets) === 1) {
            foreach (array_reverse(array_keys($this->openings)) as $number) {
                $opening = $this->openings[$number];
                if (! $opening['used'] && $opening['table'] === $target->table && $opening['verb'] === $target->verb) {
                    $this->openings[$number]['used'] = true;

                    return;
                }
            }
        }

        throw new RecordWriteRefused("A {$target->verb->value} of the record table {$target->table} was refused: a record is written only by saving or deleting its audited model, which writes the audit entry.");
    }

    /**
     * Open one statement for an audited model's save or delete, run the save, and close it again.
     *
     * @template TResult
     *
     * @param  string  $table  The model's table, unqualified.
     * @param  WriteVerb  $verb  How the save writes it.
     * @param  Closure(): TResult  $write  The save, which sends the one statement.
     * @return TResult What the save returned.
     */
    public function forRecordWrite(string $table, WriteVerb $verb, Closure $write): mixed
    {
        $number = $this->nextOpening++;
        $this->openings[$number] = ['table' => $table, 'verb' => $verb, 'used' => false];
        try {
            return $write();
        } finally {
            unset($this->openings[$number]);
        }
    }

    /**
     * Let the trail write its own tables while some work runs.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write  The trail's writing.
     * @return TResult What it returned.
     */
    public function asAuditTrail(Closure $write): mixed
    {
        $this->trailDepth++;
        try {
            return $write();
        } finally {
            $this->trailDepth--;
        }
    }

    /**
     * Let one working table be written while some work runs: the working store's way in.
     *
     * @template TResult
     *
     * @param  WorkingTable  $table  The table.
     * @param  Closure(): TResult  $write  The writing.
     * @return TResult What it returned.
     */
    public function forWorkingTable(WorkingTable $table, Closure $write): mixed
    {
        $this->openWorkingTables[$table->value] = ($this->openWorkingTables[$table->value] ?? 0) + 1;
        try {
            return $write();
        } finally {
            if (--$this->openWorkingTables[$table->value] === 0) {
                unset($this->openWorkingTables[$table->value]);
            }
        }
    }

    /**
     * Refuse a write of the trail's own tables but the trail's inserts and a kept-apart value's removal.
     *
     * @param  WriteTarget  $target  The table and verb.
     *
     * @throws RecordWriteRefused When it is not one of those.
     */
    private function checkTrailWrite(WriteTarget $target): void
    {
        $allowed = $target->verb === WriteVerb::Insert
            || ($target->verb === WriteVerb::Delete && $target->table === self::AUDIT_SENSITIVE_VALUES);
        if ($this->trailDepth === 0 || ! $allowed) {
            throw new RecordWriteRefused("The audit table {$target->table} is only ever added to, by the audit path (AUD-6).");
        }
    }
}
