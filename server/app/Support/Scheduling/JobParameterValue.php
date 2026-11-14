<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The rule for one value of a job's parameters, as a caller sends it: text, a number or true or false
 * (the contract's `jobParameters`). Whether the job takes it, and of that type, is the job's declaration,
 * checked after the input ({@see SchedulableJobs::check()}).
 */
final readonly class JobParameterValue implements DeclaresSchema, ValidationRule
{
    /** The longest text a value may be. */
    private const int MAXIMUM_LENGTH = 1000;

    /**
     * Fail a value that is none of the three, or text that is too long.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<mixed>|null  $value  Its value, as decoded from the body.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
            $fail('A parameter is text, a number, or true or false.');
        } elseif (is_string($value) && mb_strlen($value) > self::MAXIMUM_LENGTH) {
            $fail('A parameter is at most '.self::MAXIMUM_LENGTH.' characters.');
        }
    }

    /**
     * Text, a number or a boolean.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => ['string', 'number', 'boolean'], 'maxLength' => self::MAXIMUM_LENGTH];
    }
}
