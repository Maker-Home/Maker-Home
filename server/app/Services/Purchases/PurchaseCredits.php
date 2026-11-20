<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Ledger\Ledger;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What of a buyer's credit comes off a purchase (docs/design.md PAY-32, PAY-41): a buyer on record spends the
 * credit they may spend now on what they buy, before their method is charged, and a visitor has none. At its
 * first checkout, or at its completion where the credit covers it, the purchase keeps what comes off as its
 * hold, under the buyer's ledger lock, once: nothing else spends that credit or pays it out while it is open
 * ({@see PurchaseCreditHolds}), its checkout is for the rest, and placing it spends the hold on its invoice. Priced
 * again, it holds the least of its hold and its new total. While the migration that keeps the hold is pending,
 * no credit comes off a purchase.
 */
final readonly class PurchaseCredits
{
    /**
     * @param  Ledger  $ledger  The buyer's lock, and what of their credit comes off a charge under it.
     * @param  PurchaseCreditColumn  $column  Whether a purchase keeps what it holds yet.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Ledger $ledger,
        private PurchaseCreditColumn $column,
        private LoggerInterface $log,
    ) {}

    /**
     * What of its buyer's credit comes off a purchase, read under the buyer's ledger lock, which it takes for
     * the caller's transaction: what it holds, where it holds some; otherwise the least of what the buyer may
     * spend now and its total. Nothing for a buyer not on record, and while the column is pending.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @return int|Refusal In minor units; a refusal with code `notFound` for a buyer merged into another person.
     */
    public function toApply(Purchase $purchase): int|Refusal
    {
        if (! $this->column->isThere() || $purchase->buyer_person_id === null) {
            return 0;
        }
        $buyer = Person::query()->whereKey($purchase->buyer_person_id)->first();
        if ($buyer === null) {
            return 0;
        }
        $live = $this->ledger->creditToApply($buyer, $purchase->total_amount);
        if ($live instanceof Refusal) {
            return $live;
        }

        return $purchase->credit_applied > 0 ? $this->held($purchase) : $live;
    }

    /**
     * Keep what comes off a purchase as its hold, once, inside the caller's transaction and under the buyer's
     * lock {@see toApply()} took: a purchase that holds some already keeps it as it is.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @param  int  $credit  What comes off it, as {@see toApply()} gave it, in minor units.
     */
    public function hold(Purchase $purchase, int $credit): void
    {
        if (! $this->column->isThere() || $purchase->credit_applied > 0 || $credit <= 0) {
            return;
        }
        $purchase->credit_applied = $credit;
        $purchase->save();
        $this->log->info('A purchase holds its buyer\'s credit', ['purchaseId' => $purchase->public_id, 'credit' => $credit]);
    }

    /**
     * What a purchase holds of its buyer's credit, in minor units: the least of what it kept and its total.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function held(Purchase $purchase): int
    {
        return $this->column->isThere() && $purchase->credit_applied > 0 ? min($purchase->credit_applied, $purchase->total_amount) : 0;
    }

    /**
     * What a checkout of a purchase is for, in minor units: its total less what it holds.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function due(Purchase $purchase): int
    {
        return $purchase->total_amount - $this->held($purchase);
    }
}
