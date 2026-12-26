<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Contracts\Scheduling\SchedulableJob as SchedulableJobContract;
use App\Support\Contract\Example;

/**
 * A job that declares itself schedulable, as the API gives it (OPS-12).
 */
#[Example(['job' => 'sendRenewalReminders', 'description' => 'Reminds the payers whose cards expire before their next renewal.'])]
final readonly class SchedulableJob
{
    /**
     * @param  string  $job  The job's key.
     * @param  string  $description  What it does, in one sentence.
     * @param  list<SchedulableJobParameter>  $parameters  The parameters it takes.
     */
    public function __construct(
        public string $job,
        public string $description,
        public array $parameters,
    ) {}

    /**
     * The answer for a schedulable job's class.
     *
     * @param  class-string<SchedulableJobContract>  $class  The class.
     */
    public static function of(string $class): self
    {
        return new self($class::key(), $class::description(), array_map(SchedulableJobParameter::of(...), $class::parameters()));
    }
}
