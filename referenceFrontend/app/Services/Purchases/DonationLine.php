<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\PricingQuoteLine;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Http\Controllers\Public\Donations\ShowDonate;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * A donation added to something paid (docs/design.md PAY-18), for the part <x-feature::billing.donation-line> on the
 * member's side of a session's panel, on a session's held seats and on the join page: the donations it
 * offers, which are the donation items given once that the Donate page lists ({@see ShowDonate::given()}),
 * each set amount as a choice and "Other amount" for a price with no amount of its own; what a press
 * chose; and its words. What a donation costs, and whether it may be given, are the server's.
 */
final readonly class DonationLine
{
    /** The field that names the price chosen. */
    public const string PRICE_FIELD = 'itemPriceId';

    /** The field of the amount typed for "Other amount". */
    public const string AMOUNT_FIELD = 'donationAmount';

    /** The line's heading. */
    public const string TITLE = 'Add a donation';

    /** The press that takes the donation off. */
    public const string NONE = 'No donation';

    /** The choice of a price with no amount of its own. */
    public const string OTHER = 'Other amount';

    /** What a donation's line of a price says before the item's name. */
    public const string LINE_WORDS = 'Donation: ';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The currency an amount is typed in.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $organization,
    ) {}

    /**
     * The donations the line offers, in the order the API lists them: each item given once that anyone
     * may give, with each of its prices given once, a set amount in words or null for "Other amount".
     * Empty where none is offered, or the list could not be read, so no line is drawn.
     *
     * @return list<array{name: string, prices: list<array{id: string, words: ?string}>}>
     */
    public function choices(): array
    {
        $items = $this->pool->listItems(donation: true, limit: ShowDonate::LIST_LIMIT)->answer();
        if ($items instanceof Refusal) {
            return [];
        }
        $choices = [];
        foreach (array_filter($items->items, ShowDonate::given(...)) as $item) {
            $prices = self::oncePrices($item);
            if ($prices !== []) {
                $choices[] = ['name' => $item->name, 'prices' => $prices];
            }
        }

        return $choices;
    }

    /**
     * What a press chose: the price, and for a price with no amount of its own the amount typed, in minor
     * units of the organization's currency. A press that names no price, or an amount that cannot be
     * read, is refused with the words of an amount field, and nothing is sent.
     *
     * @param  Request  $request  The press.
     * @return array{priceId: string, amount: ?int, currency: ?string}|ShownRefusal
     */
    public function chosen(Request $request): array|ShownRefusal
    {
        $priceId = FormInput::text($request, self::PRICE_FIELD);
        $typed = FormInput::sent($request, self::AMOUNT_FIELD);
        $currency = $this->organization->organization()?->currency;
        if ($priceId === '') {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Choose a donation.');
        }
        if ($typed === null) {
            return ['priceId' => $priceId, 'amount' => null, 'currency' => null];
        }
        $amount = $currency === null ? null : MoneyAmount::minorUnits(trim($typed), $currency);
        if ($currency === null || $amount === null || $amount <= 0) {
            $fault = MoneyForms::amountFault($currency ?? '');

            return new ShownRefusal(RefusalCode::InvalidArgument->value, $fault, [self::AMOUNT_FIELD => $fault]);
        }

        return ['priceId' => $priceId, 'amount' => $amount, 'currency' => $currency];
    }

    /**
     * Whether a priced line is a donation, which the line draws as "Donation: {item name}".
     *
     * @param  PricingQuoteLine  $line  The line.
     */
    public static function isDonation(PricingQuoteLine $line): bool
    {
        return $line->type === InvoiceLineType::Donation;
    }

    /**
     * Whether some line of a price is a donation, so "No donation" is offered.
     *
     * @param  list<PricingQuoteLine>  $lines  The lines.
     */
    public static function given(array $lines): bool
    {
        return array_filter($lines, self::isDonation(...)) !== [];
    }

    /**
     * An item's offered prices given once, each a set amount in words or null for "Other amount".
     *
     * @param  Item  $item  The item.
     * @return list<array{id: string, words: ?string}>
     */
    private static function oncePrices(Item $item): array
    {
        $prices = array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered && $price->term === ItemPriceTerm::Once);

        return array_values(array_map(static fn (ItemPrice $price): array => [
            'id' => $price->id,
            'words' => $price->price === null ? null : MoneyAmount::shown($price->price->amount, $price->price->currency),
        ], $prices));
    }
}
