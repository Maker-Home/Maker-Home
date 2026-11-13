<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

/**
 * The arguments a schedulable job is made from: values by parameter name, already checked against what
 * the job declares ({@see SchedulableJobs::check()}), so each getter answers for a parameter of its own
 * type.
 */
final readonly class JobArguments
{
    /**
     * @param  array<string, string|int|float|bool>  $values  The values given, by parameter name.
     */
    public function __construct(public array $values = []) {}

    /**
     * Whether a value was given.
     *
     * @param  string  $name  The parameter.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /**
     * A text value.
     *
     * @param  string  $name  The parameter.
     * @param  ?string  $default  What is answered when none was given.
     *
     * @throws \LogicException When the value given is not text.
     */
    public function text(string $name, ?string $default = null): ?string
    {
        $value = $this->values[$name] ?? $default;
        if ($value !== null && ! is_string($value)) {
            throw new \LogicException("The argument {$name} is not text.");
        }

        return $value;
    }

    /**
     * A number.
     *
     * @param  string  $name  The parameter.
     * @param  int|float|null  $default  What is answered when none was given.
     *
     * @throws \LogicException When the value given is not a number.
     */
    public function number(string $name, int|float|null $default = null): int|float|null
    {
        $value = $this->values[$name] ?? $default;
        if ($value !== null && (is_bool($value) || is_string($value))) {
            throw new \LogicException("The argument {$name} is not a number.");
        }

        return $value;
    }

    /**
     * A yes or no.
     *
     * @param  string  $name  The parameter.
     * @param  bool  $default  What is answered when none was given.
     *
     * @throws \LogicException When the value given is not true or false.
     */
    public function boolean(string $name, bool $default = false): bool
    {
        $value = $this->values[$name] ?? $default;
        if (! is_bool($value)) {
            throw new \LogicException("The argument {$name} is not true or false.");
        }

        return $value;
    }
}
