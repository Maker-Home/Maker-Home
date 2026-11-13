<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use App\Enums\Scheduling\JobParameterType;

/**
 * One parameter a schedulable job declares: its name, its type and whether it must be given.
 */
final readonly class JobParameter
{
    /**
     * @param  string  $name  A lowerCamelCase name.
     * @param  JobParameterType  $type  The type a value must have.
     * @param  bool  $required  Whether a row must give it.
     *
     * @throws \InvalidArgumentException When the name is not lowerCamelCase.
     */
    public function __construct(
        public string $name,
        public JobParameterType $type,
        public bool $required = false,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException("A job's parameter is named in lowerCamelCase; '{$name}' is not.");
        }
    }
}
