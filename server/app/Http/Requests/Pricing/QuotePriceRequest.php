<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of asking a price (PAY-17, PAY-70): one thing, by its type and its id or the
 * amount the payer chose, or several things in `items`, priced together as one invoice is; and a discount
 * code if the payer has one. Which of the id and the amount a type takes is the part's that sells it: a
 * membership plan takes its id.
 */
#[NamedInput('amount', 'moneyInput')]
#[Describes('The type of the one thing whose price is asked. Sent with no items, and never with them.', field: 'type', checkedBeyondRules: true)]
#[Describes('The id of the thing, such as a plan the public can buy, for a type priced by what it is. A type whose amount is the payer\'s, such as a donation, takes amount instead.', field: 'thingId')]
#[Describes('A count of minor units.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amount.currency')]
#[Describes('Several things priced together as one invoice is, 1 to 25, in the order they are billed: an amount off is shared across the lines it applies to. Sent in place of type, thingId and amount.', field: 'items', checkedBeyondRules: true)]
#[Describes('The type of the thing.', field: 'items.*.type')]
#[Describes('The id of the thing, for a type priced by what it is.', field: 'items.*.thingId')]
#[Describes('A count of minor units.', field: 'items.*.amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'items.*.amount.currency')]
#[Describes('How many of the thing, each its own line, as each seat is. Left out, one. The lines of all the items are 25 at most.', field: 'items.*.quantity')]
#[Describes('Whom a seat at a session, or its materials, is for: the caller, or a child the caller may register. It is priced as registering that person charges it, at the member\'s price for a person in good standing or in grace and at the nonmember\'s otherwise. Left out, the caller signed in, or the member\'s price where nobody is. Another person is refused with unknownReference.', field: 'items.*.personId')]
#[Describes('The pricing level of a seat at a session, or of its materials, by its id (EVT-43): needed where the session offers several, and left out where it offers one. A level that is not one the session offers, or none named where it offers several, prices nothing, and is refused with unknownReference.', field: 'items.*.pricingLevelId')]
#[Describes('The pricing level of the one thing, a seat at a session or its materials, as for an item.', field: 'pricingLevelId')]
#[Describes('A discount code the payer typed, in any case. A code that cannot be used is refused, whatever the reason, and counted as a wrong guess against the caller\'s address.', field: 'code')]
#[Example(['type' => 'membershipTerm', 'thingId' => 'h4Tq9ZsL', 'code' => 'SPRING-25'])]
#[IdTypedBy('thingId', 'type')]
#[IdTypedBy('items.*.thingId', 'items.*.type')]
#[PartOf('pricingLevelId', 'thingId')]
#[PartOf('items.*.pricingLevelId', 'items.*.thingId')]
#[Describes('The amount the giver chooses, for a donation whose amount is chosen.', field: 'amount')]
#[Describes('The amount the giver chooses, for a donation whose amount is chosen.', field: 'items.*.amount')]
final class QuotePriceRequest extends ApiRequest
{
    /** The most things, and the most lines, one quote prices together. */
    public const int MOST_LINES = 25;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(InvoiceLineType::class)],
            'thingId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict', 'max:'.Money::LARGEST],
            'amount.currency' => ['required_with:amount', 'string', PlanFields::CURRENCY_PATTERN],
            'items' => ['sometimes', 'list', 'min:1', 'max:'.self::MOST_LINES],
            'items.*' => ['array'],
            'items.*.type' => ['required', Rule::enum(InvoiceLineType::class)],
            'items.*.thingId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'items.*.amount' => ['sometimes', 'array', 'min:1'],
            'items.*.amount.amount' => ['required_with:items.*.amount', 'integer:strict'],
            'items.*.amount.currency' => ['required_with:items.*.amount', 'string', PlanFields::CURRENCY_PATTERN],
            'items.*.quantity' => ['sometimes', 'integer:strict', 'min:1', 'max:'.self::MOST_LINES],
            'items.*.personId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'items.*.pricingLevelId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'pricingLevelId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'code' => ['sometimes', 'string', 'min:1', 'max:40'],
        ];
    }

    /**
     * The checks across fields: one thing, or items, and not both; and no more lines than a quote prices.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $items = $this->input('items');
        $single = $this->has('type') || $this->has('thingId') || $this->has('amount');
        $typed = $this->has('type');

        return [
            'type' => static function (Validator $validator) use ($items, $typed): void {
                if (! is_array($items) && ! $typed) {
                    $validator->errors()->add('type', 'Send the type of thing whose price is asked, or items.');
                }
            },
            'items' => static function (Validator $validator) use ($items, $single): void {
                if (! is_array($items)) {
                    return;
                }
                if ($single) {
                    $validator->errors()->add('items', 'Send items, or one thing by its type, and not both.');

                    return;
                }
                $lines = array_sum(array_map(static fn (mixed $item): int => is_array($item) && is_int($item['quantity'] ?? null) ? $item['quantity'] : 1, $items));
                if ($lines > self::MOST_LINES) {
                    $validator->errors()->add('items', 'At most '.self::MOST_LINES.' lines are priced together.');
                }
            },
        ];
    }

    /**
     * What is asked, in the order it is billed: each thing's type, its id, the amount chosen, how many and
     * whom it is for, the one thing sent alone as one item.
     *
     * @return list<array{type: InvoiceLineType, thingId: ?string, amount: ?Money, quantity: int, personId: ?string, pricingLevelId: ?string}>
     */
    public function items(): array
    {
        if (! $this->has('items')) {
            $thingId = $this->validated('thingId');
            $levelId = $this->validated('pricingLevelId');

            return [['type' => InvoiceLineType::from((string) $this->validated('type')), 'thingId' => is_string($thingId) ? $thingId : null, 'amount' => $this->has('amount') ? new Money((int) $this->validated('amount.amount'), (string) $this->validated('amount.currency')) : null, 'quantity' => 1, 'personId' => null, 'pricingLevelId' => is_string($levelId) ? $levelId : null]];
        }
        $items = [];
        foreach ((array) $this->validated('items') as $item) {
            $item = (array) $item;
            $amount = isset($item['amount']) ? (array) $item['amount'] : null;
            $items[] = [
                'type' => InvoiceLineType::from((string) $item['type']),
                'thingId' => isset($item['thingId']) && is_string($item['thingId']) ? $item['thingId'] : null,
                'amount' => $amount === null ? null : new Money((int) $amount['amount'], (string) $amount['currency']),
                'quantity' => is_int($item['quantity'] ?? null) ? $item['quantity'] : 1,
                'personId' => isset($item['personId']) && is_string($item['personId']) ? $item['personId'] : null,
                'pricingLevelId' => isset($item['pricingLevelId']) && is_string($item['pricingLevelId']) ? $item['pricingLevelId'] : null,
            ];
        }

        return $items;
    }

    /**
     * The code as typed; null where none was sent.
     */
    public function code(): ?string
    {
        $code = $this->validated('code');

        return is_string($code) ? $code : null;
    }
}
