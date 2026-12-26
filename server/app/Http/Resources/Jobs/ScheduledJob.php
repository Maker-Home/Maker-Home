<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\Scheduling\Schedule;
use App\Http\Resources\Reference;
use App\Models\Scheduling\ScheduledJob as ScheduledJobRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A scheduled job, as the API gives it (OPS-12, AUD-4): a built-in job named by its key,
 * with when it runs as it is declared in code, or a row a person scheduled, with the schedule chosen.
 */
#[Example(['id' => 'Bs5kD8tL', 'job' => 'sendRenewalReminders', 'builtIn' => false, 'schedule' => 'daily', 'runAt' => null, 'parameters' => ['daysAhead' => 14], 'scheduledByPersonId' => 'Fy7nG3wR', 'lastRunAt' => '2030-05-04T18:30:00Z', 'lastSuccessAt' => '2030-05-04T08:00:00Z'])]
final readonly class ScheduledJob
{
    /**
     * @param  ?PublicId  $id  The id of a job a person scheduled; null for a built-in job.
     * @param  string  $job  The job's key.
     * @param  bool  $builtIn  Whether it is a built-in job, declared in code; false for a job a person scheduled.
     * @param  ?Schedule  $schedule  The schedule a person chose for a job they scheduled; null for a built-in job, whose `timing` says when it runs.
     * @param  ?ScheduledJobTiming  $timing  When a built-in job runs, as it is declared in code. Left out for a job a person scheduled, and for a built-in job declared at none of the frequencies.
     * @param  ?\DateTimeInterface  $runAt  When a one-off job runs; null for any other.
     * @param  array<string, string|float|bool>  $parameters  Its arguments, by parameter name, a whole number as a number.
     * @param  ?PublicId  $scheduledByPersonId  Who scheduled it; null for a built-in job, one the system scheduled and one an integration key scheduled.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started; null where it has not run. Derived.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last run that succeeded started; null where none has. Derived.
     * @param  ?Reference  $scheduledByIntegrationKey  The integration key that scheduled it, where a key did; null otherwise.
     */
    public function __construct(
        public ?PublicId $id,
        public string $job,
        public bool $builtIn,
        public ?Schedule $schedule,
        #[MayBeLeftOut] #[Derived] public ?ScheduledJobTiming $timing,
        public ?\DateTimeInterface $runAt,
        public array $parameters,
        public ?PublicId $scheduledByPersonId,
        #[Derived] public ?\DateTimeInterface $lastRunAt,
        #[Derived] public ?\DateTimeInterface $lastSuccessAt,
        #[References('integrationKey')] public ?Reference $scheduledByIntegrationKey = null,
    ) {}

    /**
     * The answer for a built-in job.
     *
     * @param  string  $key  Its key.
     * @param  ?ScheduledJobTiming  $timing  When it runs, as declared; null where that is none of the frequencies.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last success started.
     */
    public static function builtIn(string $key, ?ScheduledJobTiming $timing, ?\DateTimeInterface $lastRunAt, ?\DateTimeInterface $lastSuccessAt): self
    {
        return new self(null, $key, true, null, $timing, null, [], null, $lastRunAt, $lastSuccessAt);
    }

    /**
     * The answer for a row.
     *
     * @param  ScheduledJobRecord  $row  The row, saved.
     * @param  ?\DateTimeInterface  $lastRunAt  When its last run started.
     * @param  ?\DateTimeInterface  $lastSuccessAt  When its last success started.
     * @param  array<string, string>  $keptFor  A merged person's id to the kept person's, so one who
     *                                          scheduled it and was merged since is named as the person kept.
     * @param  ?Reference  $scheduledByKey  The integration key that scheduled it; null where none did.
     */
    public static function ofRow(ScheduledJobRecord $row, ?\DateTimeInterface $lastRunAt = null, ?\DateTimeInterface $lastSuccessAt = null, array $keptFor = [], ?Reference $scheduledByKey = null): self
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
            null,
            $row->run_at,
            $parameters,
            $person instanceof PublicId ? $person : null,
            $lastRunAt,
            $lastSuccessAt,
            $scheduledByKey,
        );
    }
}
