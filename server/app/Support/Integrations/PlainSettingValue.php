<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * One value of a provider's setting in a request (docs/design.md INT-6): text, a number, or true or false.
 * Which type a key takes is its provider's manifest's, checked once the provider is known.
 */
final readonly class PlainSettingValue implements DeclaresSchema, ValidationRule
{
    /**
     * Pass a plain value.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value, as sent.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
            $fail('A setting is text, a number, true or false, or null.');
        }
    }

    /**
     * Text, a number, or true or false.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => ['string', 'number', 'boolean']];
    }
}
