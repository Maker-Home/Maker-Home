<?php

declare(strict_types=1);

namespace App\Models\Agreements;

use App\Enums\AuditAction;
use App\Models\Concerns\Audited;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Makes an agreement's version or a signature a row that is kept as it was written (docs/design.md
 * AGR-1, AGR-2): a published version is never edited, and a signature is evidence, never altered and
 * never removed, a person's other details deleted included. An update and a delete are refused, but for
 * the one change a row is ever given, a merge of two people moving a column that names a person to the
 * person kept (MEM-14), through {@see movePersonReference()} and the audit path.
 *
 * A model uses it beside {@see Audited}, taking this trait's two writes in place of that trait's:
 *
 *     use Audited, KeptAsWritten {
 *         KeptAsWritten::performUpdate insteadof Audited;
 *         KeptAsWritten::performDeleteOnModel insteadof Audited;
 *     }
 */
trait KeptAsWritten
{
    /** The column a merge is moving in the save under way; null while none is. */
    private ?string $movingPersonColumn = null;

    /**
     * The columns that name a person, which a merge alone may move.
     *
     * @return list<string>
     */
    abstract public static function personColumns(): array;

    /**
     * Move one column that names a person to the person kept by a merge (MEM-14), and save the row through
     * the audit path. Nothing else of the row changes.
     *
     * @param  string  $column  One of {@see personColumns()}.
     * @param  int  $toPersonKey  The row key of the person kept.
     *
     * @throws \LogicException When the column names no person.
     */
    public function movePersonReference(string $column, int $toPersonKey): void
    {
        if (! in_array($column, static::personColumns(), true)) {
            throw new \LogicException("The column {$column} names no person, so a merge does not move it.");
        }
        $this->setAttribute($column, $toPersonKey);
        $this->movingPersonColumn = $column;
        try {
            $this->save();
        } finally {
            $this->movingPersonColumn = null;
        }
    }

    /**
     * Refuse an update, but for a merge's move of a person, which goes through the audit path and changes
     * the one column being moved and nothing else, another column that names a person included.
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
            throw new AuditPathViolation('A published version or a signature is never changed (AGR-1, AGR-2).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Refuse a delete.
     *
     * @throws AuditPathViolation Always: a published version or a signature is never removed.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        throw new AuditPathViolation('A published version or a signature is never removed (AGR-1, AGR-2).');
    }
}
