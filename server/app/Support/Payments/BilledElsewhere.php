<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\InvoiceLine;
use App\Services\Payments\Charger;

/**
 * Who bills a thing a line is for, by the line's type (docs/design.md MIG-14; decision 21 of the plan): a
 * part that bills something another system may bill while both run registers here, from its own
 * service provider's `boot()`, how it answers whether the thing a line is for is billed elsewhere. The
 * {@see Charger} refuses an order with such a line, with no override, so a membership the import source
 * bills is never charged here. A type nobody registered is billed here alone.
 */
final class BilledElsewhere
{
    /** @var array<string, \Closure(string): bool> Whether the thing a line is for is billed elsewhere, by its id, by the line's type. */
    private array $answers = [];

    /**
     * Register how a type of line answers.
     *
     * @param  InvoiceLineType  $type  The type of line.
     * @param  \Closure(string): bool  $billedElsewhere  Whether the thing of that public id is billed by another system now.
     *
     * @throws \LogicException When the type is registered already.
     */
    public function add(InvoiceLineType $type, \Closure $billedElsewhere): void
    {
        if (isset($this->answers[$type->value])) {
            throw new \LogicException("Who bills a line of type {$type->value} is registered twice.");
        }
        $this->answers[$type->value] = $billedElsewhere;
    }

    /**
     * Whether the thing a line is for is billed by another system now.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function bills(InvoiceLine $line): bool
    {
        $answer = $this->answers[$line->type->value] ?? null;

        return $answer !== null && $answer($line->for_record);
    }

    /**
     * The types registered, in the order they were.
     *
     * @return list<InvoiceLineType>
     */
    public function types(): array
    {
        return array_map(static fn (string $type): InvoiceLineType => InvoiceLineType::from($type), array_keys($this->answers));
    }
}
