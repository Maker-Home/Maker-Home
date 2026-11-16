<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Contracts\Purchases\PurchaseType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\People\Person;
use App\Support\Ledger\DueItem;

/**
 * What a type's part made when it placed a purchase ({@see PurchaseType::place()}): the payer, each person
 * by attendee, the type of the invoice, one thing to bill for each line of the purchase in its order (what
 * it is for, its words and its term; its amount is the line's list price), where the signatures kept with
 * the purchase were signed, and what it made.
 */
final readonly class PlacedPurchase
{
    /**
     * @param  Person  $payer  Who pays the invoice: the buyer.
     * @param  array<int, Person>  $people  Each person by attendee: 0 is the buyer.
     * @param  LedgerInvoiceType  $invoiceType  The type of the invoice raised.
     * @param  list<DueItem>  $items  One for each line of the purchase, in its order.
     * @param  AgreementSigningPlace  $signingPlace  Where the signatures kept with it were signed.
     * @param  list<PurchaseMadeItem>  $made  What it made, the invoice aside, in order.
     *
     * @throws \InvalidArgumentException When no person is attendee 0.
     */
    public function __construct(
        public Person $payer,
        public array $people,
        public LedgerInvoiceType $invoiceType,
        public array $items,
        public AgreementSigningPlace $signingPlace,
        public array $made,
    ) {
        if (! isset($people[0])) {
            throw new \InvalidArgumentException('A placed purchase names its buyer as attendee 0.');
        }
    }
}
