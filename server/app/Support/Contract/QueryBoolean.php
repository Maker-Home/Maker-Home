<?php

declare(strict_types=1);

namespace App\Support\Contract;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A yes or no in a query, as a client built from the contract writes it: the text `true` or `false`
 * (the contract's `type: boolean`). Laravel's `boolean` rule takes `1` and `0` and refuses `true`, so a
 * query's boolean is this rule; the operation reads the value with `$request->boolean($name)`.
 */
final readonly class QueryBoolean implements DeclaresSchema, ValidationRule
{
    /** The texts it takes. */
    private const array TEXTS = ['true', 'false'];

    /**
     * Fail a value that is not true or false.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<mixed>|null  $value  Its value: text from a query, or a boolean.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_bool($value) && ! in_array($value, self::TEXTS, true)) {
            $fail('This is true or false.');
        }
    }

    /**
     * A boolean.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'boolean'];
    }
}
