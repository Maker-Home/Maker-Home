<?php

declare(strict_types=1);

namespace App\Contracts\Scheduling;

use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use App\Support\Scheduling\SchedulableJobs;

/**
 * A job that declares itself schedulable (docs/design.md OPS-12, D134): only a class that implements
 * this can be put on a schedule by a person, and only with the parameters it declares.
 *
 * The class says its key, what it does in one sentence and the parameters it takes, with their types,
 * and makes itself from arguments that have been checked against them. It does its work in `handle()`,
 * as a Laravel job does, which takes its collaborators as parameters and returns nothing. Its part
 * registers the class in its service provider ({@see SchedulableJobs}); a class
 * that is not registered, or that does not implement this, is never run for a row, whatever the row
 * says. A run for a person's row is the system's doing at that person's request (AUD-4).
 */
interface SchedulableJob
{
    /**
     * The job's key, unique across the system: lowerCamelCase words joined by dots, at most 200
     * characters, such as `scheduling.purgeRuns`.
     */
    public static function key(): string;

    /**
     * What the job does, in one sentence, for the person choosing it.
     */
    public static function description(): string;

    /**
     * The parameters it takes, in the order it lists them.
     *
     * @return list<JobParameter>
     */
    public static function parameters(): array;

    /**
     * The job, from arguments already checked against {@see parameters()}.
     *
     * @param  JobArguments  $arguments  The arguments.
     */
    public static function fromArguments(JobArguments $arguments): self;
}
