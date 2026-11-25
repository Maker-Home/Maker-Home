<?php

declare(strict_types=1);

namespace App\Support\Lists;

use App\Services\Lists\DayRanges;
use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The rule of a list's preset of days (docs/design.md ADM-1): a value {@see DatePreset::tryParse()} takes,
 * written in the contract as the one shared schema `datePreset`.
 */
final readonly class DatePresetRule implements DeclaresSchema, ValidationRule
{
    /**
     * Fail a value that is no preset.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as sent; anything but text is refused.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || DatePreset::tryParse($value) === null) {
            $fail(DayRanges::UNKNOWN);
        }
    }

    /**
     * The shared schema of a preset.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['$ref' => '#/components/schemas/datePreset'];
    }
}
