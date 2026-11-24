<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Services\People\ProfileFields;
use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A value of a field the organization defines in a request (docs/design.md MEM-13): a string, a number, true
 * or false, a list of strings, or null, as the field's type takes it. Which of them is the field's: the form
 * request takes the value as sent, and {@see ProfileFields::set()} holds it to the field's type with
 * {@see ProfileFieldValueCheck}, which refuses it there in that type's words.
 */
final readonly class AnyProfileFieldValue implements DeclaresSchema, ValidationRule
{
    /**
     * Any value passes here.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value: any JSON value.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void {}

    /**
     * One of the forms a value of some type takes.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['oneOf' => [
            ['type' => 'string'],
            ['type' => 'number'],
            ['type' => 'boolean'],
            ['type' => 'array', 'items' => ['type' => 'string']],
            ['type' => 'null'],
        ]];
    }
}
