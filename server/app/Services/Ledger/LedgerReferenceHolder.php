<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonReferenceHolder;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The ledger's references to people, for a merge (docs/design.md MEM-14, PAY-5, R246): who pays an
 * invoice, a payment, a credit and a payout, and the admin who raised, recorded, adjusted, released,
 * refunded, ordered or confirmed one. Each column is moved to the person kept through the row's audit path
 * ({@see KeptAsWritten::movePersonReference()}): it is the one change a ledger row is ever given, and no
 * amount, day or state moves with it. Both people's rows are kept, so what the kept person owes is the
 * two together. Nothing here stops a merge.
 *
 * Before a row is moved the merge takes both people's ledger locks, the lower row key first, the locks
 * every write of a payer's rows takes ({@see Ledger}), so a write of either payer's rows already under
 * way is finished first. The merge has locked both people's rows by then, and a write reads its payer
 * again under a shared lock of that row before it takes its own ledger lock, so a write that starts
 * during the merge waits for it, finds its payer merged and writes nothing.
 */
final readonly class LedgerReferenceHolder implements PersonReferenceHolder
{
    /** The ledger's records that name a person. */
    private const array RECORDS = [Invoice::class, InvoiceAdjustment::class, Payment::class, Credit::class, CreditRelease::class, Refund::class, CreditPayoutOrder::class, CreditPayout::class];

    /** How long a merge waits for a write of either payer's rows, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  NamedLock  $locks  Each payer's ledger lock.
     */
    public function __construct(private NamedLock $locks) {}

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
        foreach ([min($from, $to), max($from, $to)] as $payerKey) {
            if (! $this->locks->takeForTransaction(Ledger::payerLock($payerKey), self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('A write of a payer\'s ledger rows is taking too long for the merge to wait.');
            }
        }
        foreach (self::RECORDS as $record) {
            $columns = $record::personColumns();
            /** @var Builder<Invoice|InvoiceAdjustment|Payment|Credit|CreditRelease|Refund|CreditPayoutOrder|CreditPayout> $query */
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
