<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of setting a course's and a class's pay arrangement shares (docs/design.md INS-3): its
 * type and what that type needs, and nothing it does not, which the rules cannot state and the check after
 * them holds.
 */
final class PayArrangementFields
{
    /** The highest amount, in minor units. */
    public const int MOST_MINOR_UNITS = 100_000_000;

    /** What the type says. */
    public const string TYPE_WORDS = 'How the instructors are paid. Each type takes the fields it needs and no other, or the call is refused with malformed naming the field: flat takes amount and per; hourly takes amount and hours; perAttendee takes amount; feePercent takes percent and materialsFeeCounts; none takes nothing.';

    /** What the amount says. */
    public const string AMOUNT_WORDS = 'The amount, for flat, hourly and perAttendee alone: for the class or each meeting, for each hour, or for each person who showed up.';

    /** What the amount's currency says. */
    public const string CURRENCY_WORDS = 'An ISO 4217 currency code: the organization\'s own, or the call is refused with currencyRefused.';

    /** What `per` says. */
    public const string PER_WORDS = 'For flat alone: whether the amount is for the class as a whole or for each meeting of it.';

    /** What `hours` says. */
    public const string HOURS_WORDS = 'For hourly alone: whether the hours counted are those scheduled or those really taught.';

    /** What the percent says. */
    public const string PERCENT_WORDS = 'For feePercent alone: the whole percent of the class fees really collected, after refunds.';

    /** What `materialsFeeCounts` says. */
    public const string MATERIALS_WORDS = 'For feePercent alone: whether the materials fee is counted in the fees.';

    /** Which fields each type takes. */
    private const array TAKES = [
        'none' => [],
        'flat' => ['amount', 'per'],
        'hourly' => ['amount', 'hours'],
        'perAttendee' => ['amount'],
        'feePercent' => ['percent', 'materialsFeeCounts'],
    ];

    /**
     * The rules of the terms: the type required, every other field optional and held to the type after.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(PayArrangementType::class)],
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict', 'min:0', 'max:'.self::MOST_MINOR_UNITS],
            'amount.currency' => ['required_with:amount', 'string', PlanFields::CURRENCY_PATTERN],
            'per' => ['sometimes', Rule::enum(FlatPayPer::class)],
            'hours' => ['sometimes', Rule::enum(PaidHours::class)],
            'percent' => ['sometimes', 'integer:strict', 'min:1', 'max:100'],
            'materialsFeeCounts' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: the type takes each field it needs and no other.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request): array
    {
        return [
            'type' => static function (Validator $validator) use ($request): void {
                $type = $request->input('type');
                if (! is_string($type) || ! isset(self::TAKES[$type]) || $validator->errors()->has('type')) {
                    return;
                }
                foreach (['amount', 'per', 'hours', 'percent', 'materialsFeeCounts'] as $field) {
                    $takes = in_array($field, self::TAKES[$type], true);
                    $sent = $request->exists($field);
                    if ($takes && ! $sent) {
                        $validator->errors()->add($field, "An arrangement of type {$type} needs it.");
                    } elseif (! $takes && $sent) {
                        $validator->errors()->add($field, "An arrangement of type {$type} does not take it.");
                    }
                }
            },
        ];
    }

    /**
     * The terms as validated.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function terms(ApiRequest $request): PayTerms
    {
        $amount = $request->validated('amount');
        $per = $request->validated('per');
        $hours = $request->validated('hours');
        $percent = $request->validated('percent');
        $counts = $request->validated('materialsFeeCounts');

        return new PayTerms(
            PayArrangementType::from((string) $request->validated('type')),
            is_array($amount) ? new Money((int) $amount['amount'], (string) $amount['currency']) : null,
            is_string($per) ? FlatPayPer::from($per) : null,
            is_string($hours) ? PaidHours::from($hours) : null,
            is_int($percent) ? $percent : null,
            is_bool($counts) ? $counts : null,
        );
    }
}
