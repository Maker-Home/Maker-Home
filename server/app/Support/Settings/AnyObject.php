<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The parts of a structured setting to change (the contract's free-form object): a JSON object whose
 * properties are named by the setting, not by the operation. A list or a single value is refused.
 *
 * Laravel hands a rule the body decoded into PHP arrays, where `{"0": 5}` and `{}` are lists. Given the
 * field as sent, decoded with objects kept apart ({@see SettingValues::tree()}), the rule decides object
 * or list from that; without it, from the array alone.
 *
 * The contract writes it as an object of any properties. Its schema names no `type`, because the
 * generator reads a typed object as one that declares its fields; a schema with `additionalProperties`
 * is an object to every reader of it.
 */
final readonly class AnyObject implements DeclaresSchema, ValidationRule
{
    /**
     * @param  ?\Closure(): mixed  $asSent  Gives the field as sent, objects as `\stdClass`; null to judge by
     *                                      the array Laravel decoded.
     */
    public function __construct(private ?\Closure $asSent = null) {}

    /**
     * Fail a value that is not a JSON object.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value: any JSON value.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if ($this->asSent !== null) {
            if (! ($this->asSent)() instanceof \stdClass) {
                $fail('This is an object of the parts to change.');
            }

            return;
        }
        // An empty JSON object arrives as an empty array, which is a list; it changes nothing.
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $fail('This is an object of the parts to change.');
        }
    }

    /**
     * An object of any properties.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['x-freeForm' => true, 'additionalProperties' => true];
    }
}
