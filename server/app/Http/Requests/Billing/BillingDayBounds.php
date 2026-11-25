<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Http\Requests\DayRangeFields;
use App\Services\Lists\DayRanges;
use App\Support\Billing\Term;
use Illuminate\Validation\Validator;

/**
 * The two days that bound a list of the billing part (docs/design.md PAY-33): the first and the last, both
 * included, the last on or after the first and at most {@see self::MOST_DAYS} days on from it, so one call
 * costs what one season's renewals do; or in their place a preset of days, held to the same most days.
 */
trait BillingDayBounds
{
    use DayRangeFields;

    /** The most days a list spans. */
    public const int MOST_DAYS = 92;

    /** The rule of a day. */
    private const string DAY_FORMAT = 'date_format:Y-m-d';

    /**
     * The rules of the two days, each needed where no preset is sent, and of the preset.
     *
     * @return array<string, list<mixed>>
     */
    private function dayRules(): array
    {
        return [
            'from' => ['required_without:datePreset', 'string', self::DAY_FORMAT],
            'until' => ['required_without:datePreset', 'string', self::DAY_FORMAT],
            ...$this->presetRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the last day sent is on or after the first, and not too far on,
     * and a preset is not sent beside a day and covers no more days than a span sent may.
     *
     * @param  DayRanges  $ranges  Resolves a preset, to count its days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(DayRanges $ranges): array
    {
        return [...$this->presetCheck($ranges, self::MOST_DAYS), 'until' => function (Validator $validator): void {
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
     * The first day, `Y-m-d`: as sent, or as the preset resolves now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function from(DayRanges $ranges): string
    {
        return (string) $this->rangeDays($ranges)[0];
    }

    /**
     * The last day, `Y-m-d`: as sent, or as the preset resolves now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function until(DayRanges $ranges): string
    {
        return (string) $this->rangeDays($ranges)[1];
    }
}
