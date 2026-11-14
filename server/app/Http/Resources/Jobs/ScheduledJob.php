<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\Scheduling\Schedule;
use App\Models\Scheduling\ScheduledJob as ScheduledJobRecord;
use App\Support\PublicId;

/**
 * A scheduled job, as the API gives it (docs/design.md OPS-12, AUD-4): a built-in job named by its key,
 * or a row a person scheduled.
 */
final readonly class ScheduledJob
{
    /**
     * @param  ?PublicId  $id  The id of a job a person scheduled; null for a built-in job.
     * @param  string  $job  The job's key.
     * @param  bool  $builtIn  Whether it is built in.
     * @param  Schedule  $schedule  When it runs.
     * @param  ?\DateTimeInterface  $runAt  When a one-off job runs.
     * @param  array<string, string|float|bool>  $parameters  Its arguments, by parameter name, a whole number as a number.
     * @param  ?PublicId  $scheduledByPersonId  Who scheduled it; null for a built-in job and one the system scheduled.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last run that succeeded started.
     */
    public function __construct(
        public ?PublicId $id,
        public string $job,
        public bool $builtIn,
        public Schedule $schedule,
        public ?\DateTimeInterface $runAt,
        public array $parameters,
        public ?PublicId $scheduledByPersonId,
        public ?\DateTimeInterface $lastRunAt,
        public ?\DateTimeInterface $lastSuccessAt,
    ) {}

    /**
     * The answer for a built-in job.
     *
     * @param  string  $key  Its key.
     * @param  Schedule  $schedule  Its schedule.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last success started.
     */
    public static function builtIn(string $key, Schedule $schedule, ?\DateTimeInterface $lastRunAt, ?\DateTimeInterface $lastSuccessAt): self
    {
        return new self(null, $key, true, $schedule, null, [], null, $lastRunAt, $lastSuccessAt);
    }

    /**
     * The answer for a row.
     *
     * @param  ScheduledJobRecord  $row  The row, saved.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last success started.
     * @param  array<string, string>  $keptFor  A merged person's id to the kept person's, so one who
     *                                          scheduled it and was merged since is named as the person kept.
     */
    public static function ofRow(ScheduledJobRecord $row, ?\DateTimeInterface $lastRunAt = null, ?\DateTimeInterface $lastSuccessAt = null, array $keptFor = []): self
    {
        $person = $row->scheduled_by_person === null ? null : PublicId::fromText($keptFor[$row->scheduled_by_person] ?? $row->scheduled_by_person);
        $parameters = [];
        foreach ($row->parameters as $name => $value) {
            $parameters[(string) $name] = is_int($value) ? (float) $value : $value;
        }

        return new self(
            $row->publicId(),
            $row->job,
            false,
            $row->schedule,
            $row->run_at,
            $parameters,
            $person instanceof PublicId ? $person : null,
            $lastRunAt,
            $lastSuccessAt,
        );
    }
}
