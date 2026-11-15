<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\EventGround\AgeLine;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of making and changing a course shares (docs/design.md EVT-1, EVT-5, AGE-4): its name,
 * its description, its three default prices, its default length and seats, and its lines for the age
 * bands, with the checks the rules cannot state. A default sent as null is no default, and zero is free.
 */
final class CourseFields
{
    /** The most characters a name has. */
    public const int NAME_MAX = 200;

    /** A name: one line, with no control character at all. */
    public const string NAME_PATTERN = 'regex:/^[^\x00-\x1F\x7F]*$/';

    /** The most characters a description has. */
    public const int DESCRIPTION_MAX = 20000;

    /** A description: plain text, whose only control characters are tabs and line endings. */
    public const string DESCRIPTION_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';

    /** The highest default price, in minor units. */
    public const int MOST_MINOR_UNITS = 100_000_000;

    /** The longest default length of a meeting, in seconds: a day. */
    public const int MOST_LENGTH_SECONDS = 86_400;

    /** The most default seats. */
    public const int MOST_SEATS = 1000;

    /** The most lines a course is given at once. */
    public const int MOST_AGE_LINES = 20;

    /** The highest age a band can start at. */
    public const int MOST_FROM_AGE = 150;

    /** The three price fields. */
    public const array PRICES = ['memberPrice', 'nonmemberPrice', 'materialsFee'];

    /**
     * The rules of every field: the name required where a course is made, and every other field optional.
     *
     * @param  bool  $creating  Whether a course is being made, which needs its name.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $creating): array
    {
        $rules = [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:'.self::NAME_MAX, self::NAME_PATTERN],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, self::DESCRIPTION_PATTERN],
        ];
        foreach (self::PRICES as $price) {
            $rules[$price] = ['sometimes', 'nullable', 'array', 'min:1'];
            $rules[$price.'.amount'] = ['required_with:'.$price, 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS];
            $rules[$price.'.currency'] = ['required_with:'.$price, 'string', PlanFields::CURRENCY_PATTERN];
        }

        return [
            ...$rules,
            'lengthSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_LENGTH_SECONDS],
            'seats' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_SEATS],
            'ageLines' => ['sometimes', 'list', 'max:'.self::MOST_AGE_LINES],
            'ageLines.*' => ['array'],
            'ageLines.*.fromAge' => ['required', 'integer:strict', 'min:0', 'max:'.self::MOST_FROM_AGE],
            'ageLines.*.line' => ['required', Rule::enum(AgeLine::class)],
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, and no band is given two lines.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request): array
    {
        $name = $request->input('name');
        $lines = $request->input('ageLines');

        return [
            'name' => static function (Validator $validator) use ($name): void {
                if ($name === '') {
                    $validator->errors()->add('name', 'A course has a name.');
                }
            },
            'ageLines' => static function (Validator $validator) use ($lines): void {
                if (! is_array($lines)) {
                    return;
                }
                $ages = [];
                foreach ($lines as $line) {
                    $ages[] = is_array($line) && is_int($line['fromAge'] ?? null) ? $line['fromAge'] : -1;
                }
                if (count($ages) !== count(array_unique($ages))) {
                    $validator->errors()->add('ageLines', 'Each band is given one line.');
                }
            },
        ];
    }

    /**
     * A price as validated: null for none.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $field  The price's field.
     */
    public static function price(ApiRequest $request, string $field): ?Money
    {
        $price = $request->validated($field);

        return is_array($price) ? new Money((int) $price['amount'], (string) $price['currency']) : null;
    }

    /**
     * A whole number as validated: null for none.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $field  The field.
     */
    public static function number(ApiRequest $request, string $field): ?int
    {
        $number = $request->validated($field);

        return is_int($number) ? $number : null;
    }

    /**
     * The lines as validated, in the order sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return list<array{fromAge: int, line: AgeLine}>
     */
    public static function ageLines(ApiRequest $request): array
    {
        $lines = [];
        foreach ((array) $request->validated('ageLines', []) as $line) {
            $line = (array) $line;
            $lines[] = ['fromAge' => (int) $line['fromAge'], 'line' => AgeLine::from((string) $line['line'])];
        }

        return $lines;
    }

    /**
     * A description with every line ended by a line feed.
     *
     * @param  string  $description  The description as sent.
     */
    public static function description(string $description): string
    {
        return str_replace(["\r\n", "\r"], "\n", $description);
    }
}
