<?php

declare(strict_types=1);

namespace Tests\Support\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Scheduling\JobParameterType;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\Audit\Things;

/**
 * A schedulable job for the tests: it saves an audited thing under the name it is given, so a test reads
 * from the trail who the run was recorded as. It takes a name (required), a count and a flag, one of each
 * type, and fails when the name is `fail`.
 */
final readonly class RecordingSchedulableJob implements SchedulableJob
{
    /**
     * @param  string  $name  The thing's name.
     */
    public function __construct(public string $name) {}

    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'testing.recordThing';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Saves an audited thing under the name it is given.';
    }

    /**
     * A name, a count and a flag.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [
            new JobParameter('name', JobParameterType::String, true),
            new JobParameter('count', JobParameterType::Number),
            new JobParameter('flag', JobParameterType::Boolean),
        ];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  Its name.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self((string) $arguments->text('name'));
    }

    /**
     * Save the thing, or fail.
     *
     * @param  ConnectionInterface  $database  The thing's transaction.
     *
     * @throws \RuntimeException When the name is `fail`.
     */
    public function handle(ConnectionInterface $database): void
    {
        if ($this->name === 'fail') {
            throw new \RuntimeException('The job was told to fail.');
        }
        $database->transaction(function (): void {
            Things::create(['name' => $this->name]);
        });
    }
}
