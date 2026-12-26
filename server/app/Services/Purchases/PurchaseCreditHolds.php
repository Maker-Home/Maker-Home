<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Ledger\CreditHolds;
use App\Models\Purchases\Purchase;
use App\Services\Memberships\MembershipDays;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the purchases open now hold of a payer's credit (PAY-32, PAY-41): each purchase open now,
 * as {@see Purchases::openAt()} works it out, whose buyer is the payer, holds the least of what it kept at its
 * first checkout or its completion and its total as it is priced now. A purchase completed, canceled, run out
 * or ended unfulfilled holds nothing, so its credit is free again with no sweep. Nothing is stored beyond what
 * each purchase kept: the sum is worked out when asked, in one statement. While the migration that keeps the
 * hold is pending, nothing is held.
 */
final readonly class PurchaseCreditHolds implements CreditHolds
{
    /** What one purchase holds: what it kept, no more than its total. */
    private const string HELD = 'least(credit_applied, total_amount)';

    /**
     * @param  MembershipDays  $days  The time now.
     * @param  PurchaseCreditColumn  $column  Whether a purchase keeps what it holds yet.
     */
    public function __construct(
        private MembershipDays $days,
        private PurchaseCreditColumn $column,
    ) {}

    /**
     * What the purchases open now hold of a payer's credit, in minor units.
     *
     * @param  int  $payerKey  The payer's row key.
     * @param  ?int  $exceptPurchaseKey  The row key of a purchase whose hold is not counted; null for none.
     */
    #[\Override]
    public function getHeld(int $payerKey, ?int $exceptPurchaseKey = null): int
    {
        if (! $this->column->isThere()) {
            return 0;
        }
        $open = $this->holding()->where('buyer_person_id', $payerKey);
        if ($exceptPurchaseKey !== null) {
            $open->whereKeyNot($exceptPurchaseKey);
        }

        return (int) $open->sum($open->getQuery()->raw(self::HELD));
    }

    /**
     * What the purchases open now hold of each of some payers' credit, in minor units, in one statement.
     *
     * @param  list<int>  $payerKeys  The payers' row keys.
     * @return array<int, int> By the payer's row key, for each asked.
     */
    #[\Override]
    public function getHeldOfEach(array $payerKeys): array
    {
        $held = array_fill_keys($payerKeys, 0);
        if ($payerKeys === [] || ! $this->column->isThere()) {
            return $held;
        }
        foreach ($this->holding()->whereIn('buyer_person_id', $payerKeys)->selectRaw('buyer_person_id, sum('.self::HELD.') as held')->groupBy('buyer_person_id')->pluck('held', 'buyer_person_id')->all() as $payerKey => $amount) {
            $held[(int) $payerKey] = (int) $amount;
        }

        return $held;
    }

    /**
     * The purchases open now that hold some of their buyer's credit.
     *
     * @return Builder<Purchase>
     */
    private function holding(): Builder
    {
        return Purchases::openAt($this->days->now())->where('credit_applied', '>', 0);
    }
}
