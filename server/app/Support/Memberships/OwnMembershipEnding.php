<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;

/**
 * The membership of their own that a person ends as they accept a place on another payer's plan
 * (docs/design.md MEM-2, PAY-38, PAY-41): the membership, its plan, what is left of its present term from
 * today, and how much of that goes back to the payment method that paid the term; the rest is kept as the
 * person's credit. Before the accept it says what accepting would do, and after it what accepting did.
 */
final readonly class OwnMembershipEnding
{
    /**
     * @param  Membership  $membership  The membership.
     * @param  Plan  $plan  Its plan.
     * @param  Money  $unusedPart  What is left of its present term from today, tax included; nothing where none is.
     * @param  Money  $refundAmount  How much of it goes back to the payment method that paid the term; nothing where none can.
     * @param  Money  $creditAmount  How much of it is kept as the person's credit because it cannot go back to the method that paid; nothing where none is.
     * @param  ?UnusedPart  $unused  What is left with the line it is part of; null where nothing is.
     * @param  list<array{payment: Payment, amount: int}>  $refunds  What goes back through each of the person's payments that paid the term, the newest first; none where nothing goes back.
     */
    public function __construct(
        public Membership $membership,
        public Plan $plan,
        public Money $unusedPart,
        public Money $refundAmount,
        public Money $creditAmount,
        public ?UnusedPart $unused = null,
        public array $refunds = [],
    ) {}
}
