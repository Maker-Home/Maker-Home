<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Enums\AuditAction;
use App\Models\Concerns\Audited;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Makes a ledger row one that is only ever added (docs/design.md PAY-5, P7): an update and a delete are
 * refused, but for the one change a row is ever given, a merge of two people moving a column that names a
 * person to the person kept (MEM-14), through {@see movePersonReference()} and the audit path. A
 * correction is a new row that names the row it corrects.
 *
 * A model uses it beside {@see Audited}, taking this trait's two writes in place of that trait's:
 *
 *     use Audited, AppendOnly {
 *         AppendOnly::performUpdate insteadof Audited;
 *         AppendOnly::performDeleteOnModel insteadof Audited;
 *     }
 *
 * The insert is still the audited trait's, and so is the update a merge makes: it is written through the
 * audit path, as every write of a record is.
 */
trait AppendOnly
{
    /** The column a merge's move of a person is saving; null for any other save. */
    private ?string $movingColumn = null;

    /**
     * The columns that name a person, which a merge alone may move.
     *
     * @return list<string>
     */
    abstract public static function personColumns(): array;

    /**
     * Move one column that names a person to the person kept by a merge (MEM-14), and save the row through
     * the audit path. Nothing else of the row changes: a row with any other change waiting, another column
     * that names a person among them, is refused and nothing is saved.
     *
     * @param  string  $column  One of {@see personColumns()}.
     * @param  int  $toPersonKey  The row key of the person kept.
     *
     * @throws \LogicException When the column names no person.
     * @throws AuditPathViolation When anything else of the row is changed.
     */
    public function movePersonReference(string $column, int $toPersonKey): void
    {
        if (! in_array($column, static::personColumns(), true)) {
            throw new \LogicException("The column {$column} of a ledger row names no person, so a merge does not move it.");
        }
        $this->setAttribute($column, $toPersonKey);
        $this->movingColumn = $column;
        try {
            $this->save();
        } finally {
            $this->movingColumn = null;
        }
    }

    /**
     * Refuse an update, but for a merge's move of one column that names a person, which changes that
     * column alone and goes through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything but a merge's move of a person.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]);
        if ($this->movingColumn === null || array_values(array_diff($changed, [$this->movingColumn])) !== []) {
            throw new AuditPathViolation('A ledger row is never changed: a correction is a new row that names it (P7).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Refuse a delete.
     *
     * @throws AuditPathViolation Always: a ledger row is never deleted.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        throw new AuditPathViolation('A ledger row is never deleted: a correction is a new row that names it (P7).');
    }
}
