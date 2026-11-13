<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Every job that declares itself schedulable, by key: one per process, bound as a singleton
 * (docs/design.md OPS-12, D134).
 *
 * A part registers its schedulable jobs in its own service provider. This is the one place a key becomes
 * a class, and the one check of a row's arguments against what its job declares: a key nobody
 * registered, a class that does not implement {@see SchedulableJob}, a parameter the job does not take,
 * one it requires that is missing, or a value of the wrong type is refused as `notSchedulable`.
 */
final class SchedulableJobs
{
    /** @var array<string, class-string<SchedulableJob>> */
    private array $jobs = [];

    /**
     * Register a schedulable job.
     *
     * @param  string  $class  The job's class.
     *
     * @throws \LogicException When the class does not implement the contract, its key is not one, or
     *                         another class has the key.
     */
    public function register(string $class): void
    {
        if (! is_a($class, SchedulableJob::class, true)) {
            throw new \LogicException("{$class} does not declare itself schedulable.");
        }
        $key = $class::key();
        if (preg_match('/^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*$/', $key) !== 1 || strlen($key) > 200) {
            throw new \LogicException("The key of {$class} is not lowerCamelCase words joined by dots.");
        }
        if (isset($this->jobs[$key]) && $this->jobs[$key] !== $class) {
            throw new \LogicException("The job key {$key} is registered twice.");
        }
        $this->jobs[$key] = $class;
    }

    /**
     * The class a key names, when it is a registered schedulable job.
     *
     * @param  string  $key  The key, as a row or a caller gave it.
     * @return ?class-string<SchedulableJob>
     */
    public function find(string $key): ?string
    {
        return $this->jobs[$key] ?? null;
    }

    /**
     * Every registered job, ordered by key.
     *
     * @return list<class-string<SchedulableJob>>
     */
    public function all(): array
    {
        $jobs = $this->jobs;
        ksort($jobs, SORT_STRING);

        return array_values($jobs);
    }

    /**
     * Make a job from a key and its arguments, when both are what a schedulable job declares.
     *
     * @param  string  $key  The job's key.
     * @param  array<array-key, mixed>  $values  The arguments, by parameter name.
     * @return SchedulableJob|Refusal A refusal with code `notSchedulable`, naming each field at fault.
     */
    public function make(string $key, array $values): SchedulableJob|Refusal
    {
        $class = $this->find($key);
        if ($class === null) {
            return self::refused(['job' => 'No job with this key declares itself schedulable.']);
        }
        $arguments = $this->check($class, $values);

        return $arguments instanceof Refusal ? $arguments : $class::fromArguments($arguments);
    }

    /**
     * Check arguments against what a job declares.
     *
     * @param  class-string<SchedulableJob>  $class  The job.
     * @param  array<array-key, mixed>  $values  The arguments, by parameter name.
     * @return JobArguments|Refusal A refusal with code `notSchedulable`, naming each parameter at fault.
     */
    public function check(string $class, array $values): JobArguments|Refusal
    {
        $declared = [];
        foreach ($class::parameters() as $parameter) {
            $declared[$parameter->name] = $parameter;
        }
        $faults = [];
        $checked = [];
        foreach ($values as $name => $value) {
            $name = (string) $name;
            $parameter = $declared[$name] ?? null;
            if ($parameter === null) {
                $faults['parameters.'.$name] = 'The job takes no such parameter.';
            } elseif (! is_scalar($value) || ! $parameter->type->accepts($value)) {
                $faults['parameters.'.$name] = "The job takes a {$parameter->type->value} here.";
            } else {
                $checked[$name] = $value;
            }
        }
        foreach ($declared as $name => $parameter) {
            if ($parameter->required && ! array_key_exists($name, $values)) {
                $faults['parameters.'.$name] = 'The job requires this parameter.';
            }
        }

        return $faults === [] ? new JobArguments($checked) : self::refused($faults);
    }

    /**
     * The refusal of a job or arguments that are not schedulable.
     *
     * @param  array<string, string>  $fields  What is at fault.
     */
    private static function refused(array $fields): Refusal
    {
        return new Refusal(
            RefusalCode::NotSchedulable,
            'That job cannot be scheduled with those parameters.',
            'Only a job listed by listSchedulableJobs can be scheduled, with the parameters it declares; fields names what is at fault.',
            $fields,
        );
    }
}
