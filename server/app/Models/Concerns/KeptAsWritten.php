<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Enums\AuditAction;
use App\Support\Audit\AuditPathViolation;
use App\Support\People\PersonMerge;
use Illuminate\Database\Eloquent\Builder;

/**
 * Makes a record one that is kept as it was written: a ledger row (docs/design.md PAY-5, P7), whose
 * correction is a new row that names it, and an agreement's published version or a signature (AGR-1,
 * AGR-2), which is evidence, never altered and never removed, a person's other details deleted included.
 * An update and a delete are refused, but for the one change such a row is ever given: a merge of two
 * people moving a column that names the person merged to the person kept (MEM-14), through
 * {@see movePersonReference()} and the audit path. The move takes the merge itself and changes a column
 * only from the one person to the other, so nothing but a merge can say who a row now names. A row whose
 * own part allows its removal by a rule of its own, as a version of a document that nobody signed and that is
 * not current (AGR-1), says so ({@see removableUnderRule()}), and is removed through {@see removeUnderRule()}
 * alone, which the part calls once it has checked that rule under its lock. A ledger row and a signature never
 * say so.
 *
 * A model uses it beside {@see Audited}, taking this trait's two writes in place of that trait's:
 *
 *     use Audited, KeptAsWritten {
 *         KeptAsWritten::performUpdate insteadof Audited;
 *         KeptAsWritten::performDeleteOnModel insteadof Audited;
 *     }
 *
 * The insert is still the audited trait's, and so is the update a merge makes: it is written through the
 * audit path, as every write of a record is.
 */
trait KeptAsWritten
{
    /** The column a merge's move of a person is saving; null for any other save. */
    private ?string $movingPersonColumn = null;

    /** Whether the row is being removed by its part's own rule ({@see removeUnderRule()}). */
    private bool $removingUnderRule = false;

    /**
     * The columns that name a person, which a merge alone may move.
     *
     * @return list<string>
     */
    abstract public static function personColumns(): array;

    /**
     * Move one column that names the person a merge merges away to the person it keeps (MEM-14), and save
     * the row through the audit path. Nothing else of the row changes: a row with any other change
     * waiting, another column that names a person among them, is refused and nothing is saved.
     *
     * @param  string  $column  One of {@see personColumns()}.
     * @param  PersonMerge  $merge  The merge under way.
     *
     * @throws \LogicException When the column names no person, or names someone other than the person
     *                         the merge merges away.
     * @throws AuditPathViolation When anything else of the row is changed.
     */
    public function movePersonReference(string $column, PersonMerge $merge): void
    {
        if (! in_array($column, static::personColumns(), true)) {
            throw new \LogicException("The column {$column} names no person, so a merge does not move it.");
        }
        if ($this->getOriginal($column) !== $merge->from->id) {
            throw new \LogicException("The column {$column} does not name the person this merge merges away, so the merge does not move it.");
        }
        $this->setAttribute($column, $merge->to->id);
        $this->movingPersonColumn = $column;
        try {
            $this->save();
        } finally {
            $this->movingPersonColumn = null;
        }
    }

    /**
     * Whether a row of this type may be removed by its part's own rule: false but for a type that says so, as a
     * version of a document does (AGR-1).
     */
    public static function removableUnderRule(): bool
    {
        return false;
    }

    /**
     * Remove the row where the part that owns it allows it by a rule of its own, which the part has checked under
     * its lock: as a version of a document that nobody signed and that is not current (AGR-1). First runs while
     * the row says it is being removed ({@see isBeingRemovedUnderRule()}), so the files part removes the files it
     * holds and the part removes what names it; then the row is deleted through the audit path.
     *
     * @param  \Closure(): void  $first  What is removed before the row, inside the same transaction.
     *
     * @throws \LogicException When rows of this type are never removed, or no transaction is open.
     */
    public function removeUnderRule(\Closure $first): void
    {
        if (! static::removableUnderRule()) {
            throw new \LogicException('A row of this type is kept as written and never removed.');
        }
        if ($this->getConnection()->transactionLevel() === 0) {
            throw new \LogicException('A record kept as written is removed by its rule inside the transaction that checked it.');
        }
        $this->removingUnderRule = true;
        try {
            $first();
            $this->delete();
        } finally {
            $this->removingUnderRule = false;
        }
    }

    /**
     * Whether the row is being removed by its part's own rule, which alone lets what it holds go with it.
     */
    public function isBeingRemovedUnderRule(): bool
    {
        return $this->removingUnderRule;
    }

    /**
     * Refuse an update, but for a merge's move of one column that names a person, which changes that
     * column alone and goes through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything but a merge's move of one person column.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_values(array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]));
        if ($this->movingPersonColumn === null || $changed !== [$this->movingPersonColumn]) {
            throw new AuditPathViolation('A record kept as written is never changed: a ledger row is corrected by a new row that names it, and a published version or a signature stays as it is (P7, AGR-1, AGR-2).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Refuse a delete, but for a removal by the part's own rule ({@see removeUnderRule()}), which goes through the
     * audit path.
     *
     * @throws AuditPathViolation When the delete is anything but a removal by the part's own rule.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        if (! $this->removingUnderRule) {
            throw new AuditPathViolation('A record kept as written is never removed: a ledger row, a signed version and a signature stay (P7, AGR-1, AGR-2).');
        }
        $this->auditedConnection()->recordServices()->auditPath->write($this, AuditAction::Deleted, function (): bool {
            parent::performDeleteOnModel();

            return true;
        });
    }
}
