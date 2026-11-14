<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Ledger\InvoiceLineKind;
use App\Models\Ledger\InvoiceLine;
use App\Services\Payments\Charger;

/**
 * Who bills a thing a line is for, by the line's kind (docs/design.md MIG-14; decision 21 of the plan): a
 * part that bills something another system may bill while both run registers here, from its own
 * service provider's `boot()`, how it answers whether the thing a line is for is billed elsewhere. The
 * {@see Charger} refuses an order with such a line, with no override, so a membership the import source
 * bills is never charged here. A kind nobody registered is billed here alone.
 */
final class BilledElsewhere
{
    /** @var array<string, \Closure(string): bool> Whether the thing a line is for is billed elsewhere, by its id, by the line's kind. */
    private array $answers = [];

    /**
     * Register how a kind of line answers.
     *
     * @param  InvoiceLineKind  $kind  The kind of line.
     * @param  \Closure(string): bool  $billedElsewhere  Whether the thing of that public id is billed by another system now.
     *
     * @throws \LogicException When the kind is registered already.
     */
    public function add(InvoiceLineKind $kind, \Closure $billedElsewhere): void
    {
        if (isset($this->answers[$kind->value])) {
            throw new \LogicException("Who bills a line of kind {$kind->value} is registered twice.");
        }
        $this->answers[$kind->value] = $billedElsewhere;
    }

    /**
     * Whether the thing a line is for is billed by another system now.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function bills(InvoiceLine $line): bool
    {
        $answer = $this->answers[$line->kind->value] ?? null;

        return $answer !== null && $answer($line->for_record);
    }

    /**
     * The kinds registered, in the order they were.
     *
     * @return list<InvoiceLineKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (string $kind): InvoiceLineKind => InvoiceLineKind::from($kind), array_keys($this->answers));
    }
}
