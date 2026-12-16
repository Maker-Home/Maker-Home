<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\IncludedUnitType;
use App\Enums\Items\ItemPriceTerm;
use App\Http\Requests\Certifications\CertificationFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Api\InputIdNames;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemPriceInput;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of the items operations shares: an item's name and description, its prices, its included
 * units, a tax class's key, and a unit's number and where it is, with the checks the rules cannot state.
 */
final class ItemFields
{
    /** The longest name of an item. */
    public const int NAME_LENGTH = 100;

    /** The longest description of an item. */
    public const int DESCRIPTION_LENGTH = 2000;

    /** The most prices one item may be offered at. */
    public const int MOST_PRICES = 20;

    /** The most days the holder of a unit may be given to clear it once the holding ends or expires: a year. */
    public const int MOST_CLEAR_DAYS = 365;

    /** What the days to clear a unit say (SVC-15). */
    public const string CLEAR_DAYS_WORDS = 'How many days the holder of a unit has to clear it once the holding ends or expires: the unit is to be cleared by that many days after the first day the holding stands expired or ended.';

    /** The longest grace, in seconds: a year. */
    public const int MOST_GRACE_SECONDS = 31_536_000;

    /**
     * A unit's number: letters and digits, with spaces, dots and dashes inside it, at most 20 in all, and
     * no line ending. The look ahead refuses the line ending a bare `$` would let by at the end, since a
     * pattern of the contract carries no flags.
     */
    public const string NUMBER_PATTERN = 'regex:/^(?!.*\n)[A-Za-z0-9](?:[A-Za-z0-9 .-]{0,18}[A-Za-z0-9])?$/';

    /** The most rows of included units one item may have. */
    public const int MOST_INCLUDED_UNITS = 25;

    /** The most units one row of included units may include. */
    public const int MOST_UNITS_INCLUDED = 10_000;

    /** A role's id. */
    public const string ROLE_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** The field of a row of included units that names the record of each type. */
    private const array INCLUDED_ID_FIELDS = ['plan' => 'planId', 'role' => 'roleId', 'certification' => 'certificationId'];

    /** What whether the Store shows an item says (SVC-13). */
    public const string SHOWN_IN_STORE_WORDS = 'Whether the Store shows it. One not shown is on no page of the Store and in no list or search of it, and is found where listItems is kept to a program that lists it, and by its own id; whoever may take it takes it there. Not showing an item is no protection.';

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
            'prices.*.price' => ['present', 'nullable', 'integer:strict', 'min:0', 'max:'.Money::LARGEST],
        ];
    }

    /**
     * The rules of the list of included units, each what the units are included with, that record's id
     * and how many: one or more. That each row names the id of its type's record and no other is
     * {@see includedOnceEach()}'s to check; whether each record is given once, and whether the item hands
     * out numbered units, are the items part's to answer.
     *
     * @return array<string, list<mixed>>
     */
    public static function includedUnitRules(): array
    {
        return [
            'includedUnits' => ['sometimes', 'list', 'max:'.self::MOST_INCLUDED_UNITS],
            'includedUnits.*' => ['array'],
            'includedUnits.*.type' => ['required', Rule::enum(IncludedUnitType::class)],
            'includedUnits.*.planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'includedUnits.*.roleId' => ['sometimes', 'string', self::ROLE_ID_PATTERN],
            'includedUnits.*.certificationId' => ['sometimes', 'string', CertificationFields::ID_PATTERN],
            'includedUnits.*.units' => ['required', 'integer:strict', 'min:1', 'max:'.self::MOST_UNITS_INCLUDED],
        ];
    }

    /**
     * The checks of the included units the rules cannot state: each row names the id of the record its
     * type names, `planId`, `roleId` or `certificationId`, and no other; and no record is given twice.
     *
     * @param  array<mixed>|string|int|float|bool|null  $rows  The list as sent: an array once the rules
     *                                                         have passed.
     * @return \Closure(Validator): void
     */
    public static function includedOnceEach(array|string|int|float|bool|null $rows): \Closure
    {
        return static function (Validator $validator) use ($rows): void {
            if (! is_array($rows)) {
                return;
            }
            $seen = [];
            foreach (array_values($rows) as $index => $row) {
                $row = is_array($row) ? $row : [];
                $type = is_string($row['type'] ?? null) ? $row['type'] : '';
                $field = self::INCLUDED_ID_FIELDS[$type] ?? null;
                if ($field === null) {
                    continue;
                }
                foreach (self::INCLUDED_ID_FIELDS as $other) {
                    if ($other !== $field && array_key_exists($other, $row)) {
                        $validator->errors()->add("includedUnits.{$index}.{$other}", "A row of the type {$type} names its record by {$field} alone.");

                        return;
                    }
                }
                if (! array_key_exists($field, $row)) {
                    $validator->errors()->add("includedUnits.{$index}.{$field}", "A row of the type {$type} names its record by {$field}.");

                    return;
                }
                $key = $type.':'.(is_string($row[$field]) ? $row[$field] : '');
                if (isset($seen[$key])) {
                    $validator->errors()->add('includedUnits', 'Each plan, role or certification is given once.');

                    return;
                }
                $seen[$key] = true;
            }
        };
    }

    /**
     * The included units as sent, in order, each with the id of the record its type names.
     *
     * @param  array<mixed>  $rows  The list, validated.
     * @return list<IncludedUnitInput>
     */
    public static function includedUnits(array $rows): array
    {
        $included = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $type = IncludedUnitType::from((string) $row['type']);
            $included[] = new IncludedUnitInput($type, (string) $row[self::INCLUDED_ID_FIELDS[$type->value]], (int) $row['units']);
        }

        return $included;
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
