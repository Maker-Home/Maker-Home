<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;

/**
 * The input of asking what a take would charge (docs/design.md SVC-2, SVC-3, PAY-18, POR-20): the price
 * of the item, which says the item, and the amount the giver chooses where the price has none. A take
 * sends the same, with the total this answered ({@see TakeItemRequest}). Whether the price is offered,
 * and whether an amount belongs with it, are the operation's to answer, with `unknownReference` and
 * `invalidArgument`.
 */
#[Describes(PreviewItemTakeRequest::PRICE_WORDS, field: 'itemPriceId')]
#[Describes(PreviewItemTakeRequest::AMOUNT_WORDS, field: 'amount')]
#[Example(['itemPriceId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
#[PartOf('itemPriceId', 'itemId')]
final class PreviewItemTakeRequest extends ApiRequest
{
    /** What the contract says of the price. */
    public const string PRICE_WORDS = 'The price of the item to take, as the item lists it, which names the item and whether it is paid once or how often it recurs.';

    /** What the contract says of the amount the giver chooses. */
    public const string AMOUNT_WORDS = 'The amount the giver chooses for each term, a count of minor units of the organization\'s currency above nothing: given for a price with no amount, and only for one, or the take is refused with invalidArgument.';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * The rules of the price and the chosen amount, which a take checks the same way.
     *
     * @return array<string, list<mixed>>
     */
    public static function fields(): array
    {
        return [
            'itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN],
            'amount' => ['sometimes', 'integer:strict', 'min:1', 'max:'.Money::LARGEST],
        ];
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
}
