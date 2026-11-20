<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;

/**
 * The input of paying an older invoice with the payer's saved method (docs/design.md PAY-16, PAY-32): the
 * amount the caller was shown, what the method would be charged once the payer's credit comes off, which the
 * call charges or is refused.
 */
#[Describes(PayInvoiceWithSavedMethodRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[Example(['expectedTotal' => ['amount' => 1300, 'currency' => 'USD']])]
final class PayInvoiceWithSavedMethodRequest extends ApiRequest
{
    /** What the contract says of the amount the caller was shown. */
    public const string EXPECTED_TOTAL_WORDS = 'The amount the caller was shown, tax included and the payer\'s credit taken off, as readInvoice gave it, amountDue, with an amount of 0 where the credit pays it in full. Left out, the call charges what the invoice owes less the credit, unheld. Where what this call would charge, less the payer\'s credit that comes off it, is not this amount to the minor unit, the call is refused with priceChanged, which carries total, that amount, and nothing is spent, charged or written. Not asked where a charge already under way is answered.';

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ExpectedTotalField::rules(false);
    }

    /**
     * The amount the caller was shown; null where none was sent.
     */
    public function expectedTotal(): ?Money
    {
        return ExpectedTotalField::of($this);
    }
}
