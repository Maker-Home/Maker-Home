<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Ledger\AppendOnly;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The ledger's references to people, for a merge (docs/design.md MEM-14, PAY-5, R246): who pays an
 * invoice, a payment, a credit and a payout, and the admin who raised, recorded, adjusted, refunded,
 * ordered or confirmed one. Each column is moved to the person kept through the row's audit path
 * ({@see AppendOnly::movePersonReference()}): it is the one change a ledger row is ever given, and no
 * amount, day or state moves with it. Both people's rows are kept, so what the kept person owes is the
 * two together. Nothing here stops a merge.
 */
final readonly class LedgerReferenceHolder implements PersonReferenceHolder
{
    /** The ledger's records that name a person. */
    private const array RECORDS = [Invoice::class, InvoiceAdjustment::class, Payment::class, Credit::class, Refund::class, CreditPayoutOrder::class, CreditPayout::class];

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (self::RECORDS as $record) {
            $columns = $record::personColumns();
            /** @var Builder<Invoice|InvoiceAdjustment|Payment|Credit|Refund|CreditPayoutOrder|CreditPayout> $query */
            $query = $record::query();
            $rows = $query->where(static function (Builder $query) use ($columns, $from): void {
                foreach ($columns as $column) {
                    $query->orWhere($column, $from);
                }
            })->orderBy('id')->get();
            foreach ($rows as $row) {
                foreach ($columns as $column) {
                    if ($row->getAttribute($column) === $from) {
                        $row->movePersonReference($column, $to);
                    }
                }
            }
        }
    }
}
