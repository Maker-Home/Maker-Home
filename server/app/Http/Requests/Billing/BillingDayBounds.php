<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Support\Billing\Term;
use Illuminate\Validation\Validator;

/**
 * The two days that bound a list of the billing part (docs/design.md PAY-33): the first and the last, both
 * included, the last on or after the first and at most {@see self::MOST_DAYS} days on from it, so one call
 * costs what one season's renewals do.
 */
trait BillingDayBounds
{
    /** The most days a list spans. */
    public const int MOST_DAYS = 92;

    /** The rule of a day. */
    private const string DAY_FORMAT = 'date_format:Y-m-d';

    /**
     * The rules of the two days.
     *
     * @return array<string, list<string>>
     */
    private function dayRules(): array
    {
        return [
            'from' => ['required', 'string', self::DAY_FORMAT],
            'until' => ['required', 'string', self::DAY_FORMAT],
        ];
    }

    /**
     * The check the rules cannot state: the last day is on or after the first, and not too far on.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return ['until' => function (Validator $validator): void {
            $from = $this->input('from');
            $until = $this->input('until');
            if (! is_string($from) || ! is_string($until) || $validator->errors()->has('from') || $validator->errors()->has('until')) {
                return;
            }
            if ($until < $from || $until > Term::addDays($from, self::MOST_DAYS - 1)) {
                $validator->errors()->add('until', 'The last day is on or after the first, and at most '.self::MOST_DAYS.' days on.');
            }
        }];
    }

    /**
     * The first day, `Y-m-d`.
     */
    public function from(): string
    {
        return (string) $this->validated('from');
    }

    /**
     * The last day, `Y-m-d`.
     */
    public function until(): string
    {
        return (string) $this->validated('until');
    }
}
