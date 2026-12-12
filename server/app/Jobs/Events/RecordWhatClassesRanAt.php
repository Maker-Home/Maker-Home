<?php

declare(strict_types=1);

namespace App\Jobs\Events;

use App\Contracts\ActorContext;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Events\ClassRecords;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Every hour, records what each class that is over ran at, from its course as it stands, a batch at a time
 * (docs/design.md EVT-1, P6): a class whose last meeting has ended, or that is canceled, and that has no
 * record yet. A change of a course and a cancel record first, so this finds only the classes that ended
 * since. It decides nothing derived: until a class is recorded it reads what its course says, which is
 * what it ran at. Safe to run twice: a class recorded already is left. The events part's service provider
 * schedules it hourly; it takes no parameters, so a person may also schedule it.
 */
final readonly class RecordWhatClassesRanAt implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'events.recordWhatClassesRanAt';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Keeps, for each class that is over or canceled, the name, prices, seats and the rest of its course as they were, so its reports show it as it ran.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Record, a batch at a time, until none is left.
     *
     * @param  ClassRecords  $records  The writer of the record.
     * @param  CourseRepository  $courses  The classes' courses.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ClassRecords $records, CourseRepository $courses, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($records, $courses, $log): bool {
                self::recordAll($records, $courses, $log);

                return true;
            });

            return;
        }
        self::recordAll($records, $courses, $log);
    }

    /**
     * Record them, as whoever is acting.
     *
     * @param  ClassRecords  $records  The writer of the record.
     * @param  CourseRepository  $courses  The classes' courses.
     * @param  LoggerInterface  $log  The log.
     */
    private static function recordAll(ClassRecords $records, CourseRepository $courses, LoggerInterface $log): void
    {
        $recorded = 0;
        do {
            $batch = $records->recordSomeOver($courses);
            $recorded += $batch;
        } while ($batch > 0);
        if ($recorded > 0) {
            $log->info('What classes that are over ran at was recorded', ['classes' => $recorded]);
        }
    }
}
