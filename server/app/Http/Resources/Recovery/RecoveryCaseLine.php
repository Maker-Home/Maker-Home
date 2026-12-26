<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Recovery\RecoveryCaseLineView;

/**
 * One line of the ledger a case of a failed payment is about, as the API gives it (PAY-22,
 * PAY-34): its invoice, the line, what it says and what it still owes.
 */
#[Example(['invoiceId' => 'Zr2gY6nB', 'lineId' => 'Ug3wK7bN', 'words' => 'Individual membership, one month'])]
final readonly class RecoveryCaseLine
{
    /**
     * @param  PublicId  $invoiceId  The invoice the line is on.
     * @param  PublicId  $lineId  The line.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $owed  What it still owes.
     */
    public function __construct(
        public PublicId $invoiceId,
        public PublicId $lineId,
        public string $words,
        public Money $owed,
    ) {}

    /**
     * The answer for one line.
     *
     * @param  RecoveryCaseLineView  $view  The line as it stands.
     * @param  string  $currency  The currency it is in.
     *
     * @throws \LogicException For an invoice id that is not a public id, which an invoice never has.
     */
    public static function of(RecoveryCaseLineView $view, string $currency): self
    {
        $invoiceId = PublicId::fromText($view->invoiceId);
        if (! $invoiceId instanceof PublicId) {
            throw new \LogicException('A line is on an invoice with a public id.');
        }

        return new self($invoiceId, $view->line->publicId(), $view->line->words, new Money($view->owed, $currency));
    }
}
