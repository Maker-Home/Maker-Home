<?php

declare(strict_types=1);

namespace App\Jobs\Queues;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Queues\QueueSummaries;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Posts each queue's daily summary to the admin channels it is set to (docs/design.md QUE-4, SLK-6). It
 * decides nothing about the items, which are worked out when asked. Safe to run twice: a summary goes
 * to a place once a day, and a summary a place could not take is handed over again by a later run that
 * day. The queues part's service provider schedules it hourly; it takes no
 * parameters, so a person may also schedule it. It is not a queued job: the scheduler runs it in the
 * tick.
 */
final readonly class PostQueueSummaries implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'queues.postSummaries';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Posts each queue\'s daily summary to the admin channels it is set to, once a day.';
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
     * @param  QueueSummaries  $summaries  Posts them.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(QueueSummaries $summaries, LoggerInterface $log, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::key()), function () use ($summaries, $log): bool {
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
     * @param  QueueSummaries  $summaries  Posts them.
     * @param  LoggerInterface  $log  The log.
     */
    private function post(QueueSummaries $summaries, LoggerInterface $log): void
    {
        $log->info('Queue summaries handed to their places', ['places' => $summaries->post()]);
    }
}
