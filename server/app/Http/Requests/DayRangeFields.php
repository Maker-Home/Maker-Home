<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Lists\DatePreset;
use App\Support\Lists\DatePresetRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The preset of a list's range of days (docs/design.md ADM-1, API-5), for a form request that declares
 * its range with {@see DayRange}: the preset's rule, the check that it is not sent beside a bound, its
 * words when it is no preset, and the range's bounds as the list reads them, as sent or as the preset
 * resolves them now ({@see DayRanges}). A request adds {@see presetRules()} to its rules beside its
 * bounds and {@see presetCheck()} to its `after()`, and reads its bounds with {@see rangeDays()} or
 * {@see rangeMoments()}.
 */
trait DayRangeFields
{
    /**
     * The rule of the preset.
     *
     * @return array<string, list<mixed>>
     */
    protected function presetRules(): array
    {
        return [self::dayRange()->preset => ['sometimes', new DatePresetRule]];
    }

    /**
     * The checks the rules cannot state: a preset is not sent beside either bound, and, for a list that caps
     * its span, a preset covers no more days than the cap as it resolves today.
     *
     * @param  ?DayRanges  $ranges  Resolves a preset; null for a list that caps nothing.
     * @param  ?int  $mostDays  The most days the list covers, both ends counted; null for no cap.
     * @param  (\Closure(): bool)|null  $unbounded  Whether the caller is not held to the cap, asked only of a
     *                                              preset that covers more; null where every caller is.
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    protected function presetCheck(?DayRanges $ranges = null, ?int $mostDays = null, ?\Closure $unbounded = null): array
    {
        $range = self::dayRange();

        return [$range->preset => function (Validator $validator) use ($range, $ranges, $mostDays, $unbounded): void {
            $sent = $this->input($range->preset);
            if ($sent === null) {
                return;
            }
            if ($this->input($range->from) !== null || $this->input($range->to) !== null) {
                $validator->errors()->add($range->preset, DayRanges::BOTH);

                return;
            }
            $preset = is_string($sent) ? DatePreset::tryParse($sent) : null;
            if ($ranges === null || $mostDays === null || $preset === null) {
                return;
            }
            [$first, $last] = $ranges->days($preset);
            $days = (int) (new \DateTimeImmutable($first, new \DateTimeZone('UTC')))->diff(new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->days + 1;
            if ($days > $mostDays && ($unbounded === null || ! $unbounded())) {
                $validator->errors()->add($range->preset, "Choose a range of {$mostDays} days or fewer.");
            }
        }];
    }

    /**
     * The words of a preset that is not one.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return [self::dayRange()->preset => DayRanges::UNKNOWN];
    }

    /**
     * The preset asked for; null where none was sent.
     */
    public function rangePreset(): ?DatePreset
    {
        $preset = $this->validated(self::dayRange()->preset);

        return is_string($preset) ? DatePreset::tryParse($preset) : null;
    }

    /**
     * The first and last day of a range of days, both in: as sent, or the days the preset covers today.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     * @return array{0: ?string, 1: ?string} `Y-m-d` each; null for a bound not sent.
     */
    protected function rangeDays(DayRanges $ranges): array
    {
        $preset = $this->rangePreset();
        if ($preset !== null) {
            return $ranges->days($preset);
        }
        $range = self::dayRange();
        $from = $this->validated($range->from);
        $to = $this->validated($range->to);

        return [is_string($from) ? $from : null, is_string($to) ? $to : null];
    }

    /**
     * The bounds of a range of moments, the first in and the second out, in UTC: as sent, or the moments
     * the preset covers today.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} Null for a bound not sent.
     */
    protected function rangeMoments(DayRanges $ranges): array
    {
        $utc = new \DateTimeZone('UTC');
        $preset = $this->rangePreset();
        if ($preset !== null) {
            [$from, $to] = $ranges->moments($preset);

            return [$from->setTimezone($utc), $to->setTimezone($utc)];
        }
        $range = self::dayRange();
        $read = function (string $field): ?\DateTimeImmutable {
            $value = $this->validated($field);

            return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
        };

        return [$read($range->from), $read($range->to)];
    }

    /**
     * The range the request declares.
     *
     * @throws \LogicException When it declares none.
     */
    private static function dayRange(): DayRange
    {
        return DayRange::of(static::class) ?? throw new \LogicException(static::class.' declares no range of days.');
    }
}
