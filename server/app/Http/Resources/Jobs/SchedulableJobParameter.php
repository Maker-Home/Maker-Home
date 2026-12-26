<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\Scheduling\JobParameterType;
use App\Support\Contract\Example;
use App\Support\Scheduling\JobParameter;

/**
 * One parameter a schedulable job declares, as the API gives it (OPS-12).
 */
#[Example(['name' => 'daysAhead', 'type' => 'number', 'required' => false])]
final readonly class SchedulableJobParameter
{
    /**
     * @param  string  $name  The parameter's name, a key of a job's parameters.
     * @param  JobParameterType  $type  The type its value has.
     * @param  bool  $required  Whether it must be given.
     */
    public function __construct(
        public string $name,
        public JobParameterType $type,
        public bool $required,
    ) {}

    /**
     * The answer for a declared parameter.
     *
     * @param  JobParameter  $parameter  The parameter.
     */
    public static function of(JobParameter $parameter): self
    {
        return new self($parameter->name, $parameter->type, $parameter->required);
    }
}
