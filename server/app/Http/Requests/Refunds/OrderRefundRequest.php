<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use Illuminate\Validation\Validator;

/**
 * The input of ordering a refund of a payment (docs/design.md PAY-10): what goes back in all, why, and,
 * where the admin chooses, what goes back of each line the payment paid, and whether the member's
 * paid-through day moves back, which is no when it is left out (D223).
 */
#[Describes('What goes back in all, tax included: at most what is left of the payment to give back, or it is refused with refundTooLarge.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the payment\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Describes('Why it goes back, as the admin writes it.', field: 'reason')]
#[Describes('What goes back of each line the payment paid, adding up to the amount. Left out, the amount is taken from the lines in the order the payment paid them. Each line is named once, and what goes back of them adds up to the amount.', field: 'lines', checkedBeyondRules: true)]
#[Describes('A line the payment paid, or it is refused with unknownReference.', field: 'lines.*.lineId')]
#[Describes('What goes back of it, tax included, a count of minor units above nothing.', field: 'lines.*.amount')]
#[Describes('Whether the member\'s paid-through day moves back once the money went back: the term it gives back no longer counts toward it. Left out, it is no, and nothing moves. A yes is taken only where every line it gives back is a membership term, given back whole, or it is refused with paidThroughStays.', field: 'movesPaidThroughBack')]
#[Example(['amount' => ['amount' => 1500, 'currency' => 'USD'], 'reason' => 'The class was cancelled.'])]
#[PartOf('lines.*.lineId', 'paymentId')]
final class OrderRefundRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...LedgerFields::moneyRules('amount'),
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
            ...LedgerFields::refundLineRules(),
            'movesPaidThroughBack' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: each line is named once, and the lines named add up to the amount.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['lines' => LedgerFields::refundLinesCheck($this)];
    }

    /**
     * What goes back in all.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * Whether the paid-through day moves back: no where it is left out.
     */
    public function movesPaidThroughBack(): bool
    {
        return $this->validated('movesPaidThroughBack') === true;
    }

    /**
     * What goes back of each line named; null to spread the amount.
     *
     * @return ?list<array{lineId: string, amount: int}>
     */
    public function lines(): ?array
    {
        $lines = $this->validated('lines');

        return LedgerFields::refundLines(is_array($lines) ? $lines : null);
    }
}
