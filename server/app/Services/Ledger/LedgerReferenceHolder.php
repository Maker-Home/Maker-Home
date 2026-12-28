<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\CreditVoid;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The ledger's references to people, for a merge (MEM-14, PAY-5): who pays an
 * invoice, a payment, a credit and a payout, and the admin who raised, recorded, adjusted, released,
 * refunded, ordered, confirmed or voided one. Each column is moved to the person kept through the row's audit path
 * ({@see KeptAsWritten::movePersonReference()}): it is the one change a ledger row is ever given, and no
 * amount, day or state moves with it. Both people's rows are kept, so what the kept person owes is the
 * two together. Nothing here stops a merge.
 *
 * The merge takes both people's ledger locks, the lower row key first, the locks every write of a payer's
 * rows takes ({@see Ledger}), before it locks their rows, so a write of either payer's rows already under
 * way is finished first, and one that starts during the merge waits for it at the ledger lock, then reads
 * its payer again, finds them merged and writes nothing. Before a row is moved they are asked again here,
 * which costs nothing once held.
 */
final readonly class LedgerReferenceHolder implements PersonReferenceHolder
{
    /** The ledger's records that name a person. */
    private const array RECORDS = [Invoice::class, InvoiceAdjustment::class, Payment::class, PaymentVoid::class, Credit::class, CreditRelease::class, CreditVoid::class, Refund::class, CreditPayoutOrder::class, CreditPayout::class];

    /**
     * @param  Ledger  $ledger  Each payer's ledger lock.
     */
    public function __construct(private Ledger $ledger) {}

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
     * Move every reference to the person merged, under both payers' ledger locks.
     *
     * @param  PersonMerge  $merge  The merge.
     *
     * @throws \RuntimeException When a write of either payer's rows holds its lock past the wait.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        $this->ledger->lockLedgersOf([], [$from, $to]);
        foreach (self::RECORDS as $record) {
            $columns = $record::personColumns();
            /** @var Builder<Invoice|InvoiceAdjustment|Payment|PaymentVoid|Credit|CreditRelease|CreditVoid|Refund|CreditPayoutOrder|CreditPayout> $query */
            $query = $record::query();
            $rows = $query->where(static function (Builder $query) use ($columns, $from): void {
                foreach ($columns as $column) {
                    $query->orWhere($column, $from);
                }
            })->orderBy('id')->get();
            foreach ($rows as $row) {
                foreach ($columns as $column) {
                    if ($row->getAttribute($column) === $from) {
                        $row->movePersonReference($column, $merge);
                    }
                }
            }
        }
    }
}
