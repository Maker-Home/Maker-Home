<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Services\Events\PricingLevels;
use App\Support\Events\PricingLevelInput;
use App\Support\Memberships\Money;

/**
 * The pricing levels a course or a general event is given whole (docs/design.md EVT-43, EVT-5), as
 * `createCourse`, `changeCourse`, `createEvent` and `changeEvent` take them: one to eight, in the order they
 * stand, each with its id where it keeps a level the record has, its name, a line of description, its three
 * prices and the most registrations of it at one event. A price left out or null is none, which is never
 * zero: zero is free. Numbers are taken only as JSON numbers. Every operation names the one schema.
 */
final readonly class PricingLevelFields
{
    /** The field. */
    public const string FIELD = PricingLevels::FIELD;

    /** The schema's name in the contract. */
    public const string SCHEMA = 'pricingLevelInput';

    /** The most characters of a level's name. */
    public const int NAME_MAX = 100;

    /** The most characters of a level's description. */
    public const int DESCRIPTION_MAX = 300;

    /** The most registrations a level may be limited to. */
    public const int MOST_LIMIT = 10_000;

    /** The highest price, in minor units. */
    public const int MOST_MINOR_UNITS = 100_000_000;

    /** One line: no control character at all. */
    public const string LINE_PATTERN = 'regex:/^[^\x00-\x1F\x7F]*$/';

    /** What the list says: in the contract. */
    public const string WORDS = 'Its pricing levels, whole: one to eight, in the order a page shows them, each one of the ways it is registered for, such as Regular and VIP, or a class with one of three kits. A level sent with the id of one of its own is kept and changed; one with no id is new; one of its own left out is retired, never deleted, and stays with the people registered as it. A record always keeps one level. Where there are several, each has a name, and no two the same, or the call is refused with malformed; where there is one, it may have none, and no page names it. An id that is not one of its own levels is refused with unknownReference. Each price is in the organization\'s currency, or the call is refused with currencyRefused.';

    /** What a level's id says. */
    public const string ID_WORDS = 'The id of the level of its own it keeps; left out or null for a new level.';

    /** What a level's name says. */
    public const string NAME_WORDS = 'What the level is called, one line, such as VIP or Kit B. Needed where there are several.';

    /** What a level's description says. */
    public const string DESCRIPTION_WORDS = 'One line that says what the level gives, shown beside it; left out or null for none.';

    /** What a level's member's price says. */
    public const string MEMBER_WORDS = 'The price for a member, before tax and any discount. Left out or null, it is not set; zero is free.';

    /** What a level's nonmember's price says. */
    public const string NONMEMBER_WORDS = 'The price for a nonmember, before tax and any discount. Left out or null, it is not set; zero is free. An event for members has none.';

    /** What a level's materials fee says. */
    public const string MATERIALS_WORDS = 'The materials fee, beside either price, billed as a line of its own. Left out or null, there is none; zero is none charged.';

    /** What an amount says. */
    public const string AMOUNT_WORDS = 'A count of minor units, nothing or more.';

    /** What a currency says. */
    public const string CURRENCY_WORDS = 'An ISO 4217 currency code: the organization\'s own.';

    /** What a level's limit says. */
    public const string LIMIT_WORDS = 'The most registrations of this level at one event, counted as seats are and inside the event\'s seats; a level that reaches it is sold out. Left out or null, there is no such number.';

    /**
     * The rules of the list.
     *
     * @param  bool  $required  Whether it must be sent.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $required = false): array
    {
        $rules = [
            self::FIELD => [$required ? 'required' : 'sometimes', 'list', 'min:1', 'max:'.PricingLevels::MOST],
            self::FIELD.'.*' => ['array'],
            self::FIELD.'.*.id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{22}$/'],
            self::FIELD.'.*.name' => ['sometimes', 'nullable', 'string', 'max:'.self::NAME_MAX, self::LINE_PATTERN],
            self::FIELD.'.*.description' => ['sometimes', 'nullable', 'string', 'max:'.self::DESCRIPTION_MAX, self::LINE_PATTERN],
            self::FIELD.'.*.limit' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_LIMIT],
        ];
        foreach (['memberPrice', 'nonmemberPrice', 'materialsFee'] as $price) {
            $field = self::FIELD.'.*.'.$price;
            $rules[$field] = ['sometimes', 'nullable', 'array', 'min:1'];
            $rules[$field.'.amount'] = ['required_with:'.$field, 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS];
            $rules[$field.'.currency'] = ['required_with:'.$field, 'string', EventFields::CURRENCY_PATTERN];
        }

        return $rules;
    }

    /**
     * The levels as sent, in order; null where they were not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<PricingLevelInput>
     */
    public static function input(ApiRequest $request): ?array
    {
        $sent = $request->validated(self::FIELD);

        return is_array($sent) ? self::levels($sent) : null;
    }

    /**
     * The levels from a body's list, as validated.
     *
     * @param  array<array-key, mixed>  $sent  The list.
     * @return list<PricingLevelInput>
     */
    public static function levels(array $sent): array
    {
        $levels = [];
        foreach (array_values($sent) as $level) {
            $level = is_array($level) ? $level : [];
            $levels[] = new PricingLevelInput(
                is_string($level['id'] ?? null) ? $level['id'] : null,
                is_string($level['name'] ?? null) ? $level['name'] : null,
                is_string($level['description'] ?? null) ? $level['description'] : null,
                self::money($level['memberPrice'] ?? null),
                self::money($level['nonmemberPrice'] ?? null),
                self::money($level['materialsFee'] ?? null),
                is_int($level['limit'] ?? null) ? $level['limit'] : null,
            );
        }

        return $levels;
    }

    /**
     * An amount as validated: null for none.
     *
     * @param  array<array-key, mixed>|null  $price  The object sent, an amount and a currency as the rules checked them, or null.
     */
    private static function money(mixed $price): ?Money
    {
        return is_array($price) && is_int($price['amount'] ?? null) && is_string($price['currency'] ?? null) ? new Money($price['amount'], $price['currency']) : null;
    }
}
