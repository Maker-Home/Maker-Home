<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ChangeItemRequest;
use App\ApiClient\ChangeItemRequestPrices;
use App\ApiClient\CreateItemRequest;
use App\ApiClient\CreateItemRequestPrices;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * An item form's fields as the item operations take them (createItem, changeItem): its name and
 * description, who can buy it, its prices, each a row of a term and an amount typed in whole units of the
 * organization's currency and sent as the count of minor units the API takes ({@see MoneyAmount}), or
 * "Any amount" where the giver chooses, a row left empty or ticked Remove being ignored, its grace typed in days
 * and sent in seconds, and whether it is offered; a new one also whether it is a donation and whether it has
 * numbered units, which never change. A price or a number that is not one, a price both typed and left to
 * the giver, no price at all, or a choice not in the contract's list cannot be sent, so it is answered here
 * as the API answers a malformed field, on that field; everything else is the API's to judge. A change sends
 * every field, its prices whole, since a price left out is taken off.
 */
final readonly class ItemInput
{
    /** Seconds in a day: the grace is typed in days. */
    public const int DAY = 86400;

    /** The most days a grace may be typed as: a year, as the operations allow. */
    public const int MOST_DAYS = 365;

    /** The rows of the prices, each by its place: `prices[0][term]`. */
    public const string PRICES = 'prices';

    /** A row's term. */
    public const string TERM = 'term';

    /** A row's amount. */
    public const string AMOUNT = 'amount';

    /** A row's box where the giver chooses the amount. */
    public const string ANY_AMOUNT = 'anyAmount';

    /** A row's box that leaves its price out. */
    public const string REMOVE = 'remove';

    /** How many empty rows the form draws under the prices. */
    public const int EMPTY_ROWS = 3;

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

    /**
     * @param  Request  $request  The form's request.
     * @param  string  $currency  The organization's currency, which every amount is in.
     */
    public function __construct(private Request $request, private string $currency) {}

    /**
     * The item to make.
     *
     * @return CreateItemRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toCreate(): CreateItemRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $prices = array_map(static fn (array $price): CreateItemRequestPrices => new CreateItemRequestPrices($price['term'], $price['amount']), $read['prices']);

        return new CreateItemRequest($read['name'], $prices, $this->request->input('numbered') === '1', $read['takenBy'], $read['gracePeriodSeconds'],
            description: $read['description'], donation: $this->request->input('donation') === '1', offered: $read['offered']);
    }

    /**
     * The item's fields as they now stand.
     *
     * @return ChangeItemRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toChange(): ChangeItemRequest|Refusal
    {
        $read = $this->read();
        if ($read instanceof Refusal) {
            return $read;
        }
        $prices = array_map(static fn (array $price): ChangeItemRequestPrices => new ChangeItemRequestPrices($price['term'], $price['amount']), $read['prices']);

        return new ChangeItemRequest(name: $read['name'], description: $read['description'], prices: $prices, takenBy: $read['takenBy'],
            gracePeriodSeconds: $read['gracePeriodSeconds'], offered: $read['offered']);
    }

    /**
     * Every field but whether it is a donation and whether it has numbered units.
     *
     * @return array{name: string, description: ?string, prices: list<array{term: ItemPriceTerm, amount: ?int}>, takenBy: ItemTakenBy, gracePeriodSeconds: int, offered: bool}|Refusal
     */
    private function read(): array|Refusal
    {
        $faults = [];
        $prices = [];
        $rows = $this->request->input(self::PRICES);
        foreach (is_array($rows) ? $rows : [] as $place => $row) {
            $row = is_array($row) ? $row : [];
            $field = self::PRICES.'.'.$place.'.'.self::AMOUNT;
            $typed = is_string($row[self::AMOUNT] ?? null) ? trim($row[self::AMOUNT]) : '';
            $any = ($row[self::ANY_AMOUNT] ?? null) === '1';
            if (($row[self::REMOVE] ?? null) === '1' || ($typed === '' && ! $any)) {
                continue;
            }
            $term = is_string($row[self::TERM] ?? null) ? ItemPriceTerm::tryFrom($row[self::TERM]) : null;
            if ($term === null) {
                $faults[self::PRICES.'.'.$place.'.'.self::TERM] = 'Choose a term.';

                continue;
            }
            if ($typed !== '' && $any) {
                $faults[$field] = 'Enter an amount or choose Any amount, not both.';

                continue;
            }
            $amount = $any ? null : MoneyAmount::minorUnits($typed, $this->currency);
            if (! $any && $amount === null) {
                $decimals = MoneyAmount::decimals($this->currency);
                $faults[$field] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, with at most '.$decimals.' decimal places.';

                continue;
            }
            $prices[] = ['term' => $term, 'amount' => $amount];
        }
        if ($prices === [] && $faults === []) {
            $faults['prices'] = 'Give at least one price.';
        }
        $days = filter_var(trim($this->text('gracePeriodDays')), FILTER_VALIDATE_INT);
        if ($days === false || $days < 0 || $days > self::MOST_DAYS) {
            $faults['gracePeriodSeconds'] = 'Enter a whole number of days, up to '.self::MOST_DAYS.'.';
        }
        $takenBy = ItemTakenBy::tryFrom($this->text('takenBy'));
        if ($takenBy === null) {
            $faults['takenBy'] = 'Choose who can buy it.';
        }
        if ($faults !== [] || $takenBy === null || $days === false) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOT_SENT, 'The frontend could not send a field: a price or a number it cannot read, no price, or a choice not in the list.', $faults, null, null, null, null, null, null, null, null, null, null, null));
        }
        $description = trim($this->text('description'));

        return [
            'name' => $this->text('name'),
            'description' => $description === '' ? null : $description,
            'prices' => $prices,
            'takenBy' => $takenBy,
            'gracePeriodSeconds' => $days * self::DAY,
            'offered' => $this->request->boolean('offered'),
        ];
    }

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation.
     * @return string Empty when it was not sent or is not text.
     */
    private function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_string($value) ? $value : '';
    }
}
