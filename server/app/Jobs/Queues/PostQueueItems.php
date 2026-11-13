<?php

declare(strict_types=1);

namespace App\Jobs\Queues;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Queues\QueueSummaries;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Posts each new item of a queue set to post each item to the admin channels it is set to (docs/design.md
 * QUE-4, SLK-6). It decides nothing about the items, which are worked out when asked. Safe to run twice:
 * an item goes to a place once. The queues part's service provider schedules it every minute; it takes no
 * parameters, so a person may also schedule it. It is not a queued job: the scheduler runs it in the tick.
 */
final readonly class PostQueueItems implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'queues.postNewItems';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Posts each new item of a queue set to post each item to the admin channels it is set to, once.';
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
     */
    public function handle(QueueSummaries $summaries, LoggerInterface $log): void
    {
        $handed = $summaries->postNewItems();
        if ($handed > 0) {
            $log->info('Queue items handed to their places', ['places' => $handed]);
        }
    }
}
