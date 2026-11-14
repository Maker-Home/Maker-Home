<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\People\Person;

/**
 * What a list of invoices is kept to (docs/design.md ADM-1, PAY-5): a payer, a kind, where they stand,
 * when they were raised, and whether something on them is past its due day. Each left null keeps nothing
 * out.
 */
final readonly class InvoiceFilter
{
    /**
     * @param  ?Person  $payer  Only this payer's.
     * @param  ?LedgerInvoiceKind  $kind  Only of this kind.
     * @param  ?LedgerInvoiceState  $state  Only those that stand so now.
     * @param  ?\DateTimeImmutable  $raisedFrom  Only those raised at or after this moment.
     * @param  ?\DateTimeImmutable  $raisedBefore  Only those raised before this moment.
     * @param  ?bool  $overdue  Only those with something owed past its due day, when true; only those
     *                          without, when false.
     */
    public function __construct(
        public ?Person $payer = null,
        public ?LedgerInvoiceKind $kind = null,
        public ?LedgerInvoiceState $state = null,
        public ?\DateTimeImmutable $raisedFrom = null,
        public ?\DateTimeImmutable $raisedBefore = null,
        public ?bool $overdue = null,
    ) {}
}
