<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * The type of a parameter a schedulable job declares (the contract's `schedulableJob.parameters.type`).
 */
enum JobParameterType: string
{
    /** Text. */
    case String = 'string';

    /** A whole or a decimal number. */
    case Number = 'number';

    /** True or false. */
    case Boolean = 'boolean';

    /**
     * Whether a value given for a parameter is of this type. A boolean is never a number.
     *
     * @param  string|int|float|bool  $value  The value.
     */
    public function accepts(string|int|float|bool $value): bool
    {
        return match ($this) {
            self::String => is_string($value),
            self::Number => is_int($value) || is_float($value),
            self::Boolean => is_bool($value),
        };
    }
}
