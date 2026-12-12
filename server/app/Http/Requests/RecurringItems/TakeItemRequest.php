<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;

/**
 * The input of taking an item (docs/design.md SVC-2, SVC-3, PAY-16, PAY-18, POR-20): the price of the
 * item, which says the item, the amount the giver chooses where the price has none, both as its preview
 * takes them ({@see PreviewItemTakeRequest}), and the total the preview answered, which the take charges
 * or is refused. Whether the price is offered, and whether an amount belongs with it, are the operation's
 * to answer, with `unknownReference` and `invalidArgument`.
 */
#[Describes(PreviewItemTakeRequest::PRICE_WORDS, field: 'itemPriceId')]
#[Describes(PreviewItemTakeRequest::AMOUNT_WORDS, field: 'amount')]
#[Describes(TakeItemRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[Example(['itemPriceId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'expectedTotal' => ['amount' => 3500, 'currency' => 'USD']])]
#[PartOf('itemPriceId', 'itemId')]
final class TakeItemRequest extends ApiRequest
{
    /** What the contract says of the amount the caller was shown. */
    public const string EXPECTED_TOTAL_WORDS = ExpectedTotalField::WORDS_BEFORE.'previewItemTake of the same price and amount gave it as amountDue'.ExpectedTotalField::WORDS_AFTER;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...PreviewItemTakeRequest::fields(), ...ExpectedTotalField::rules(true)];
    }

    /**
     * The public id of the price.
     */
    public function itemPriceId(): string
    {
        return (string) $this->validated('itemPriceId');
    }

    /**
     * The amount the giver chose; null where none was sent.
     */
    public function amount(): ?int
    {
        $amount = $this->validated('amount');

        return is_int($amount) ? $amount : null;
    }

    /**
     * The amount the caller was shown, which every take sends.
     *
     * @throws \LogicException When it is missing, which the rules never let by.
     */
    public function expectedTotal(): Money
    {
        return ExpectedTotalField::of($this) ?? throw new \LogicException('expectedTotal is required.');
    }
}
