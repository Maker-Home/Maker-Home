<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * One value of a plugin's setting of type `choice` or `choiceMap` in a request (docs/design.md INT-17): an
 * object. Its shape is the manifest's, checked once the plugin is known ({@see SettingPicks}).
 */
final readonly class PickSettingValue implements DeclaresSchema, ValidationRule
{
    /**
     * Pass an object.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value, as sent.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $fail('A pick, or a map of picks, is an object.');
        }
    }

    /**
     * An object.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'object', 'x-freeForm' => true, 'additionalProperties' => true];
    }
}
