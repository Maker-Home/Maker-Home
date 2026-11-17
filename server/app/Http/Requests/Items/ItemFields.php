<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Support\Items\ItemPriceInput;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of the items operations shares: an item's name and description, its prices, a tax
 * class's key, and a unit's number and where it is, with the checks the rules cannot state.
 */
final class ItemFields
{
    /** The longest name of an item. */
    public const int NAME_LENGTH = 100;

    /** The longest description of an item. */
    public const int DESCRIPTION_LENGTH = 2000;

    /** The most prices one item may be offered at. */
    public const int MOST_PRICES = 20;

    /** The highest price of one term, in minor units. */
    public const int MOST_MINOR_UNITS = 100_000_000_000;

    /** The longest grace, in seconds: a year. */
    public const int MOST_GRACE_SECONDS = 31_536_000;

    /**
     * A unit's number: letters and digits, with spaces, dots and dashes inside it, at most 20 in all, and
     * no line ending. The look ahead refuses the line ending a bare `$` would let by at the end, since a
     * pattern of the contract carries no flags.
     */
    public const string NUMBER_PATTERN = 'regex:/^(?!.*\n)[A-Za-z0-9](?:[A-Za-z0-9 .-]{0,18}[A-Za-z0-9])?$/';

    /** The longest description of where a unit is. */
    public const int LOCATION_LENGTH = 200;

    /**
     * The rules of the list of prices, each a term and the amount of one term of it, or null for an amount
     * the giver chooses. A term may stand more than once, at different amounts.
     *
     * @param  bool  $required  Whether the list must be sent.
     * @return array<string, list<mixed>>
     */
    public static function priceRules(bool $required): array
    {
        return [
            'prices' => [$required ? 'required' : 'sometimes', 'list', 'min:1', 'max:'.self::MOST_PRICES],
            'prices.*' => ['array'],
            'prices.*.term' => ['required', Rule::enum(ItemPriceTerm::class)],
            'prices.*.price' => ['present', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS],
        ];
    }

    /**
     * The check that no price is given twice among the prices: a term may stand more than once, at
     * different amounts, and at most once with no amount.
     *
     * @param  array<mixed>|string|int|float|bool|null  $terms  The list as sent: an array once the rules
     *                                                          have passed.
     * @return \Closure(Validator): void
     */
    public static function pricesOnceEach(array|string|int|float|bool|null $terms): \Closure
    {
        return static function (Validator $validator) use ($terms): void {
            if (! is_array($terms)) {
                return;
            }
            $seen = [];
            foreach ($terms as $term) {
                $term = is_array($term) ? $term : [];
                $length = is_string($term['term'] ?? null) ? $term['term'] : '';
                $amount = $term['price'] ?? null;
                $key = $length.':'.(is_int($amount) ? (string) $amount : (is_null($amount) ? 'any' : '?'));
                if (isset($seen[$key])) {
                    $validator->errors()->add('prices', is_null($amount)
                        ? 'A term has Any amount once at most.'
                        : 'Each amount is given once on a term.');

                    return;
                }
                $seen[$key] = true;
            }
        };
    }

    /**
     * The check that a text field sent is not empty, which the rules other than `required` let by.
     *
     * @param  bool  $sentEmpty  Whether the field was sent as an empty string.
     * @param  string  $field  The field.
     * @param  string  $words  What is said of it.
     * @return \Closure(Validator): void
     */
    public static function notEmpty(bool $sentEmpty, string $field, string $words): \Closure
    {
        return static function (Validator $validator) use ($sentEmpty, $field, $words): void {
            if ($sentEmpty) {
                $validator->errors()->add($field, $words);
            }
        };
    }

    /**
     * The prices as sent, in order.
     *
     * @param  array<mixed>  $terms  The list, validated.
     * @return list<ItemPriceInput>
     */
    public static function terms(array $terms): array
    {
        $prices = [];
        foreach ($terms as $term) {
            $term = (array) $term;
            $prices[] = new ItemPriceInput(ItemPriceTerm::from((string) $term['term']), is_int($term['price'] ?? null) ? $term['price'] : null);
        }

        return $prices;
    }
}
