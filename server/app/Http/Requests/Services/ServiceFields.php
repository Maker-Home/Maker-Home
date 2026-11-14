<?php

declare(strict_types=1);

namespace App\Http\Requests\Services;

use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Memberships\Money;
use App\Support\Services\ServiceTermPrice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of the services operations shares: a service's name, its terms with their prices, a tax
 * class's key, and a unit's number and where it is, with the checks the rules cannot state.
 */
final class ServiceFields
{
    /** The longest name of a service. */
    public const int NAME_LENGTH = 100;

    /** The highest price of one term, in minor units. */
    public const int MOST_MINOR_UNITS = 100_000_000_000;

    /** The longest grace, in seconds: a year. */
    public const int MOST_GRACE_SECONDS = 31_536_000;

    /**
     * A tax class's key, as the tax table keeps it. The look ahead refuses the line ending a bare `$`
     * would let by at the end, since a pattern of the contract carries no flags.
     */
    public const string TAX_CLASS_KEY_PATTERN = 'regex:/^(?!.*\n)[a-z][A-Za-z0-9]{0,39}$/';

    /**
     * A unit's number: letters and digits, with spaces, dots and dashes inside it, at most 20 in all, and
     * no line ending, as for a tax class's key.
     */
    public const string NUMBER_PATTERN = 'regex:/^(?!.*\n)[A-Za-z0-9](?:[A-Za-z0-9 .-]{0,18}[A-Za-z0-9])?$/';

    /** The longest description of where a unit is. */
    public const int LOCATION_LENGTH = 200;

    /**
     * The rules of the list of terms, each a length and the price of one term of it.
     *
     * @param  bool  $required  Whether the list must be sent.
     * @return array<string, list<mixed>>
     */
    public static function termRules(bool $required): array
    {
        return [
            'terms' => [$required ? 'required' : 'sometimes', 'list', 'min:1', 'max:'.count(PlanTerm::cases())],
            'terms.*' => ['array'],
            'terms.*.term' => ['required', Rule::enum(PlanTerm::class)],
            'terms.*.price' => ['required', 'array'],
            'terms.*.price.amount' => ['required', 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS],
            'terms.*.price.currency' => ['required', 'string', PlanFields::CURRENCY_PATTERN],
        ];
    }

    /**
     * The check that no length is given twice among the terms.
     *
     * @param  array<mixed>|string|int|float|bool|null  $terms  The list as sent: an array once the rules
     *                                                          have passed.
     * @return \Closure(Validator): void
     */
    public static function termsOnceEach(array|string|int|float|bool|null $terms): \Closure
    {
        return static function (Validator $validator) use ($terms): void {
            if (! is_array($terms)) {
                return;
            }
            $lengths = [];
            foreach ($terms as $term) {
                $lengths[] = is_array($term) && is_string($term['term'] ?? null) ? $term['term'] : '';
            }
            if (count($lengths) !== count(array_unique($lengths))) {
                $validator->errors()->add('terms', 'Each length is given once.');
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
     * The terms as sent, in order.
     *
     * @param  array<mixed>  $terms  The list, validated.
     * @return list<ServiceTermPrice>
     */
    public static function terms(array $terms): array
    {
        $prices = [];
        foreach ($terms as $term) {
            $term = (array) $term;
            $price = (array) $term['price'];
            $prices[] = new ServiceTermPrice(PlanTerm::from((string) $term['term']), new Money((int) $price['amount'], (string) $price['currency']));
        }

        return $prices;
    }
}
