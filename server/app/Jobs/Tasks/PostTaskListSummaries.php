<?php

declare(strict_types=1);

namespace App\Jobs\Tasks;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Tasks\TaskListSummaries;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Posts each task list's daily summary to the admin channels it is set to (docs/design.md QUE-4, SLK-6). It
 * decides nothing about the tasks, which are worked out when asked. Safe to run twice: a summary goes
 * to a place once a day, and a summary a place could not take is handed over again by a later run that
 * day. The task lists part's service provider schedules it hourly; it takes no
 * parameters, so a person may also schedule it. It is not a queued job: the scheduler runs it in the
 * tick.
 */
final readonly class PostTaskListSummaries implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'tasks.postSummaries';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Posts each task list\'s daily summary to the admin channels it is set to, once a day.';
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
     * Post.
     *
     * @param  TaskListSummaries  $summaries  Posts them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(TaskListSummaries $summaries, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), function () use ($summaries, $log): bool {
                $this->post($summaries, $log);

                return true;
            });

            return;
        }
        $this->post($summaries, $log);
    }

    /**
     * Hand the posts over, as whoever is acting.
     *
     * @param  TaskListSummaries  $summaries  Posts them.
     * @param  LoggerInterface  $log  The log.
     */
    private function post(TaskListSummaries $summaries, LoggerInterface $log): void
    {
        $log->info('Task list summaries handed to their places', ['places' => $summaries->post()]);
    }
}
