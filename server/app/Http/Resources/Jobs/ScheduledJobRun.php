<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\Scheduling\ScheduledJobRunState;
use App\Enums\Scheduling\SchedulerRunStatus;
use App\Support\Contract\Example;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One run of a scheduled job, as the API gives it (OPS-12). A run that was skipped reads as
 * failed: it did not do its work.
 */
#[Example(['id' => 'Bs5kD8tL', 'job' => 'sendRenewalReminders', 'scheduledJobId' => 'Pm3xR7cV', 'state' => 'succeeded', 'processId' => 48213, 'host' => 'app-1', 'startedAt' => '2030-05-04T18:30:00Z', 'endedAt' => '2030-05-04T08:00:12Z'])]
final readonly class ScheduledJobRun
{
    /**
     * @param  PublicId  $id  The run's id.
     * @param  string  $job  The job's key.
     * @param  ?PublicId  $scheduledJobId  The job a person scheduled that it ran for; null for a built-in job's run.
     * @param  ScheduledJobRunState  $state  How it stands.
     * @param  int  $processId  The process it ran in.
     * @param  string  $host  The host it ran on.
     * @param  \DateTimeInterface  $startedAt  When it started.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it runs.
     */
    public function __construct(
        public PublicId $id,
        public string $job,
        public ?PublicId $scheduledJobId,
        public ScheduledJobRunState $state,
        public int $processId,
        public string $host,
        public \DateTimeInterface $startedAt,
        public ?\DateTimeInterface $endedAt,
    ) {}

    /**
     * The answer for a row of `scheduler_runs`.
     *
     * @param  \stdClass  $row  The row.
     *
     * @throws \LogicException When a stored id is not a public id, which only a broken row can be.
     */
    public static function of(\stdClass $row): self
    {
        $id = PublicId::fromText((string) $row->public_id);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A run row carries a public id.');
        }
        $scheduledJobId = $row->scheduled_job_id === null ? null : PublicId::fromText((string) $row->scheduled_job_id);

        return new self(
            $id,
            (string) $row->job,
            $scheduledJobId instanceof PublicId ? $scheduledJobId : null,
            SchedulerRunStatus::from((string) $row->state)->answered(),
            (int) $row->process_id,
            (string) $row->host,
            CarbonImmutable::parse((string) $row->started_at),
            $row->ended_at === null ? null : CarbonImmutable::parse((string) $row->ended_at),
        );
    }
}
