<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Ledger\ReceiptSentences;

/**
 * What the receipt of a payment says about a line of one type it paid (docs/design.md PAY-13, SVC-8): a
 * recurring item's says how it is stopped. The part that owns what a type of line is for registers one in
 * {@see ReceiptSentences}, so the ledger's receipt names no part. Asked when the receipt is sent, outside
 * any transaction, for each line the payment paid something of.
 */
interface ReceiptSentence
{
    /**
     * The sentence for one line the payment paid; empty for none.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  Person  $payer  Whom the receipt goes to.
     */
    public function getSentence(InvoiceLine $line, Person $payer): string;
}
