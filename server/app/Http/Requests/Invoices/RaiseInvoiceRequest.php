<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoices;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of raising an invoice by hand (PAY-19): the person who pays, its lines, the
 * reason and the day it is due. A line raised by hand is a fee or a materials fee, with its words and its
 * amount before tax: what a line pays for a term, a seat or a donation is raised by the part that owns it,
 * never by hand.
 */
#[Describes('The person who pays it.', field: 'personId')]
#[Describes('Its lines, in the order they are shown.', field: 'lines')]
#[Describes('What the line says, for the payer.', field: 'lines.*.words')]
#[Describes('Its amount before tax, a count of minor units above nothing.', field: 'lines.*.amount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the invoice is refused with currencyRefused.', field: 'lines.*.amount.currency')]
#[Describes('Why it is raised, as the payer will read it.', field: 'reason')]
#[Describes('The day it is due, in the organization\'s time zone. Left out, it is due today.', field: 'dueOn')]
#[Example(['personId' => 'Kq7m8sHd', 'lines' => [['type' => 'fee', 'words' => 'A replaced saw blade', 'amount' => ['amount' => 1500, 'currency' => 'USD']]], 'reason' => 'A blade broken in use.'])]
#[JudgedAsPath('personId', aboutPerson: true)]
#[Describes('The amount of the line before tax.', field: 'lines.*.amount')]
final class RaiseInvoiceRequest extends ApiRequest
{
    /** The types of line an admin raises by hand. */
    public const array TYPES_BY_HAND = [InvoiceLineType::Fee, InvoiceLineType::MaterialsFee];

    /** The most lines one invoice raised by hand has. */
    private const int MOST_LINES = 50;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['required', 'string', LedgerFields::ID_PATTERN],
            'lines' => ['required', 'list', 'min:1', 'max:'.self::MOST_LINES],
            'lines.*' => ['array'],
            'lines.*.type' => ['required', Rule::enum(InvoiceLineType::class)->only(self::TYPES_BY_HAND)],
            'lines.*.words' => ['required', 'string', 'min:1', 'max:200'],
            ...LedgerFields::moneyRules('lines.*.amount'),
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
            'dueOn' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
        ];
    }

    /** The payer, by public id. */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }

    /**
     * The lines as sent, in order.
     *
     * @return list<array{type: InvoiceLineType, words: string, amount: Money}>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ((array) $this->validated('lines') as $line) {
            $line = (array) $line;
            $lines[] = ['type' => InvoiceLineType::from((string) $line['type']), 'words' => (string) $line['words'], 'amount' => LedgerFields::money((array) $line['amount'])];
        }

        return $lines;
    }

    /** Why. */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /** The day it is due; null for today. */
    public function dueOn(): ?string
    {
        $day = $this->validated('dueOn');

        return is_string($day) ? $day : null;
    }
}
