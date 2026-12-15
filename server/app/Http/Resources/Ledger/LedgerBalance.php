<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Http\Resources\Memberships\Money;
use App\Support\Ledger\PayerBalance;

/**
 * Where a person's account stands, as the API gives it (docs/design.md PAY-5, PAY-32, PAY-41, P6): what
 * they owe, how much of it is overdue, and what they have in credit, each added up from the ledger's rows
 * when it is read. It is a field of the person's record, of the session of their money (D187).
 */
final readonly class LedgerBalance
{
    /**
     * @param  Money  $owed  What they owe on every invoice to them.
     * @param  Money  $overdue  What of that is past its due day.
     * @param  Money  $inCredit  What they have in credit, spent against what they owe or paid out by an admin.
     * @param  Money  $awaitingDecision  Credit held for the treasurer's decision, which is not spent until then.
     */
    public function __construct(
        public Money $owed,
        public Money $overdue,
        public Money $inCredit,
        public Money $awaitingDecision,
    ) {}

    /**
     * The answer for a person's balance.
     *
     * @param  PayerBalance  $balance  Their balance.
     */
    public static function of(PayerBalance $balance): self
    {
        return new self(Money::of($balance->owed), Money::of($balance->overdue), Money::of($balance->inCredit), Money::of($balance->awaitingDecision));
    }
}
