<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Services\Settings\SettingsStore;
use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A setting's new value in a request (the contract's `x-freeForm`): any JSON value, since its shape
 * belongs to the setting. The form request takes it as sent; {@see SettingsStore} checks it against the
 * setting's own declaration and the part's check, and refuses it there.
 */
final readonly class AnyValue implements DeclaresSchema, ValidationRule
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
     * A value of any type.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['x-freeForm' => true];
    }
}
