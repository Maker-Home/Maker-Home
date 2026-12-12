<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Ledger\ReceiptSentence;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;

/**
 * What the receipt of a payment says about a line of a recurring item that is no donation (docs/design.md
 * SVC-8, PAY-13): how it is stopped, by the one rule of {@see RecurringItemStopSentences}, on the receipt of
 * its first payment and of every renewal alike, as a donation's own receipt says it for a donation. Only a
 * holding nobody assigned is the payer's to stop; a line of an item paid once, of an assigned holding, or
 * of one that no longer runs says nothing.
 */
final readonly class RecurringItemReceiptSentence implements ReceiptSentence
{
    /**
     * @param  RecurringItemReader  $reader  The holding a line is for.
     * @param  RecurringItemStopSentences  $stopping  The sentence that says how it is stopped.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private RecurringItemStopSentences $stopping,
    ) {}

    /**
     * The sentence for a line of a holding; empty for any other.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  Person  $payer  Whom the receipt goes to.
     */
    #[\Override]
    public function getSentence(InvoiceLine $line, Person $payer): string
    {
        $holding = $this->reader->find($line->for_record);
        if ($holding === null || $holding->assigned_by_person_id !== null) {
            return '';
        }

        return $this->stopping->sentence($holding, $payer, 'You can stop your '.$this->reader->view($holding)->item->name.' at any time');
    }
}
