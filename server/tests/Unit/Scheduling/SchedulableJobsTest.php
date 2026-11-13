<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Catalogue\RefusalCode;
use App\Jobs\Scheduling\PurgeSchedulerRuns;
use App\Jobs\Scheduling\RunDeferredSteps;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use App\Support\Scheduling\SchedulableJobs;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scheduling\NotSchedulableJob;
use Tests\Support\Scheduling\RecordingSchedulableJob;

/**
 * The register of schedulable jobs (docs/design.md OPS-12, D134): only a class that declares itself
 * schedulable is registered, a key becomes only a registered class, and arguments are checked against
 * what the job declares, each fault named.
 */
final class SchedulableJobsTest extends TestCase
{
    public function test_a_class_that_does_not_declare_itself_schedulable_is_never_registered(): void
    {
        $this->expectException(\LogicException::class);
        (new SchedulableJobs)->register(NotSchedulableJob::class);
    }

    public function test_a_key_names_only_a_registered_job_and_the_list_is_by_key(): void
    {
        $jobs = new SchedulableJobs;
        $jobs->register(RunDeferredSteps::class);
        $jobs->register(PurgeSchedulerRuns::class);
        $jobs->register(PurgeSchedulerRuns::class);

        $this->assertSame(PurgeSchedulerRuns::class, $jobs->find('scheduling.purgeRuns'));
        $this->assertNull($jobs->find(PurgeSchedulerRuns::class));
        $this->assertNull($jobs->find('testing.recordThing'));
        $this->assertSame([RunDeferredSteps::class, PurgeSchedulerRuns::class], $jobs->all());
        $refused = $jobs->make(NotSchedulableJob::class, []);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::NotSchedulable, ['job']], [$refused->code, array_keys($refused->fields)]);
    }

    public function test_arguments_are_checked_against_what_the_job_declares(): void
    {
        $jobs = new SchedulableJobs;
        $refused = $jobs->check(RecordingSchedulableJob::class, ['count' => true, 'flag' => 'yes', 'other' => 1, 'more' => [1]]);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NotSchedulable, $refused->code);
        $this->assertSame(['parameters.count', 'parameters.flag', 'parameters.more', 'parameters.name', 'parameters.other'], $this->sortedKeys($refused->fields));
    }

    public function test_arguments_that_fit_make_the_job(): void
    {
        $jobs = new SchedulableJobs;
        $jobs->register(RecordingSchedulableJob::class);
        $arguments = $jobs->check(RecordingSchedulableJob::class, ['name' => 'a', 'count' => 2.5, 'flag' => false]);

        $this->assertInstanceOf(JobArguments::class, $arguments);
        $this->assertSame([2.5, false, true], [$arguments->number('count'), $arguments->boolean('flag', true), $arguments->has('name')]);
        $job = $jobs->make('testing.recordThing', ['name' => 'made', 'count' => 3]);
        $this->assertInstanceOf(RecordingSchedulableJob::class, $job);
        $this->assertSame('made', $job->name);
    }

    public function test_a_key_that_is_not_dotted_lower_camel_case_is_refused(): void
    {
        $jobs = new SchedulableJobs;
        $job = new class('x') implements SchedulableJob
        {
            /**
             * @param  string  $name  Unused.
             */
            public function __construct(public string $name) {}

            /**
             * A key with a space.
             */
            #[\Override]
            public static function key(): string
            {
                return 'Not a key';
            }

            /**
             * Nothing.
             */
            #[\Override]
            public static function description(): string
            {
                return 'Nothing.';
            }

            /**
             * None.
             *
             * @return list<JobParameter>
             */
            #[\Override]
            public static function parameters(): array
            {
                return [];
            }

            /**
             * Itself.
             *
             * @param  JobArguments  $arguments  None.
             */
            #[\Override]
            public static function fromArguments(JobArguments $arguments): self
            {
                return new self('x');
            }
        };

        $this->expectException(\LogicException::class);
        $jobs->register($job::class);
    }

    /**
     * The keys of a map, in order.
     *
     * @param  array<string, string>  $fields  The map.
     * @return list<string>
     */
    private function sortedKeys(array $fields): array
    {
        $keys = array_keys($fields);
        sort($keys, SORT_STRING);

        return $keys;
    }
}
