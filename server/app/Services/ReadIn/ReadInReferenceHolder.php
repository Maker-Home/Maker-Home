<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Concerns\KeptAsWritten;
use App\Models\ReadIn\ExternalSale;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The read-in part's references to people, for a merge (docs/design.md MEM-14, PAY-61): the member a sale
 * taken outside belongs to. Each is moved to the person kept through the row's audit path
 * ({@see KeptAsWritten::movePersonReference()}), as the ledger's holder moves a payment's payer: it is the
 * one change a sale is ever given, and no amount, day or place moves with it. Nothing here stops a merge.
 *
 * The merge locks both people's rows before it asks the holders, and a sale's first write locks the row
 * of the person it names ({@see ExternalSales}), so a sale written while a merge is under way waits for it
 * and then names the person kept. Before the migration that adds the sales has run, there is nothing to
 * move.
 */
final readonly class ReadInReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ExternalSalesTable  $table  Whether the sales' table is there yet.
     */
    public function __construct(private ExternalSalesTable $table) {}

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every sale of the person merged to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        foreach (ExternalSale::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $sale) {
            $sale->movePersonReference('person_id', $merge);
        }
    }
}
