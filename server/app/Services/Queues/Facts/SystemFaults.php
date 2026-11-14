<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Queues\QueueRecordKind;
use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Backups\BackupStatus;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Integrations\ProviderFaults;
use App\Services\JobQueue\StuckJobWatch;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueSettingNames;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The items of the system faults queue (docs/design.md QUE-3, LOG-5, OPS-36, R40, R107), read from what
 * each part already records. Where a fault has a fact that changes, the item holds while the fact holds:
 *
 * - a job that failed for good, while its row is in Laravel's `failed_jobs`: it leaves when it is tried
 *   again;
 * - a job a worker holds longer than the setting allows, while it is held ({@see StuckJobWatch::stuck()});
 * - a delivery of a hook that failed and can still be replayed, as the hooks part answers it: it leaves
 *   when it is replayed, and when its subscription is removed;
 * - a run of a scheduled job that failed, until a later run of the same job succeeds, and by age at the
 *   latest;
 * - a backup gone stale, while {@see BackupStatus} says it is, as the newest line its watch logged.
 *
 * A provider's fault and a line of the stored log at error have no fact that changes afterwards, so each
 * leaves by age, after the hours a setting gives (R40). A line of the stored log is
 * its item by the line's own id, which listLogEntries gives and takes as a filter. A line that reports a
 * fault this queue shows by its own record names that fault, so the fault shows once: the error a
 * provider's fault logs ({@see ProviderFaults::LOGGED_FAULT_ID}), and the lines that carry
 * {@see SHOWN_AS}.
 */
final readonly class SystemFaults implements QueueReader
{
    /** The context field of a log line that reports a fault this queue shows by its own record. */
    public const string SHOWN_AS = 'systemFaultShownAs';

    /** The fault a line reports: a job held too long, shown as the job. */
    public const string SHOWN_AS_STUCK_JOB = 'stuckJob';

    /** The fault a line reports: a backup gone stale, shown as the newest such line while it is stale. */
    public const string SHOWN_AS_STALE_BACKUP = 'staleBackup';

    /** The fault a line reports: a scheduled job's run that failed, shown as the run. */
    public const string SHOWN_AS_SCHEDULED_JOB_RUN = 'scheduledJobRun';

    /**
     * @param  WorkingStore  $store  Reads the working tables the faults are in.
     * @param  SettingsReader  $settings  How long a fault without a changing fact stays.
     * @param  StuckJobWatch  $stuckJobs  Which jobs are held too long now.
     * @param  WebhookDeliveries  $deliveries  Which failed deliveries can still be replayed.
     * @param  BackupStatus  $backups  Whether the backup is stale now.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private SettingsReader $settings,
        private StuckJobWatch $stuckJobs,
        private WebhookDeliveries $deliveries,
        private BackupStatus $backups,
        private ClockInterface $clock,
    ) {}

    /**
     * Every fault in the queue now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return $this->read(null);
    }

    /**
     * How many faults are in the queue now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->read(null));
    }

    /**
     * One fault, while it is in the queue.
     *
     * @param  PublicId  $recordId  The id of its record.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        return $this->read($recordId->value)[0] ?? null;
    }

    /**
     * The faults, or those of one record id, each record once.
     *
     * @param  ?string  $only  The one record id to read; null for every fault.
     * @return list<QueueFact>
     */
    private function read(?string $only): array
    {
        $since = CarbonImmutable::instance($this->clock->now())->utc()->subHours(max(1, $this->settings->integer(QueueSettingNames::FAULT_HOURS)));
        $facts = [];
        foreach ([
            ...$this->failedJobs($only),
            ...$this->stuckJobs($only),
            ...$this->failedDeliveries($only),
            ...$this->failedRuns($since, $only),
            ...$this->providerFaults($since, $only),
            ...$this->loggedErrors($since, $only),
            ...$this->staleBackup($only),
        ] as $fact) {
            $facts[$fact->kind->value.':'.$fact->recordId->value] ??= $fact;
        }

        return array_values($facts);
    }

    /**
     * The jobs that failed for good and carry the queue's facts.
     *
     * @param  ?string  $only  The one item id to read; null for every one.
     * @return list<QueueFact>
     */
    private function failedJobs(?string $only): array
    {
        $facts = [];
        $rows = $this->store->table(WorkingTable::FailedJobs)->where('payload', 'like', '%'.QueuedJobFacts::opening($only).'%')->orderBy('id')->get(['payload', 'failed_at']);
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            $job = is_array($payload) ? QueuedJobFacts::fromPayload($payload) : null;
            $id = $job === null ? null : PublicId::fromText($job->id);
            if ($id instanceof PublicId && ($only === null || $id->value === $only)) {
                $facts[] = new QueueFact(QueueRecordKind::JobQueueItem, $id, null, CarbonImmutable::parse((string) $row->failed_at, 'UTC')->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The jobs a worker holds too long now.
     *
     * @param  ?string  $only  The one item id to read; null for every one.
     * @return list<QueueFact>
     */
    private function stuckJobs(?string $only): array
    {
        $facts = [];
        foreach ($this->stuckJobs->stuck() as $stuck) {
            if ($only === null || $stuck['id']->value === $only) {
                $facts[] = new QueueFact(QueueRecordKind::JobQueueItem, $stuck['id'], null, $stuck['since']->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The deliveries of hooks that stand failed and can still be replayed.
     *
     * @param  ?string  $only  The one delivery id to read; null for every one.
     * @return list<QueueFact>
     */
    private function failedDeliveries(?string $only): array
    {
        $facts = [];
        foreach ($this->deliveries->replayableFailures($only) as $row) {
            $id = PublicId::fromText($row->public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::WebhookDelivery, $id, null, CarbonImmutable::parse($row->last_attempt_at ?? $row->updated_at)->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The runs of scheduled jobs that failed since a moment, each while no later run of the same job has
     * succeeded.
     *
     * @param  CarbonImmutable  $since  The oldest a run's end may be.
     * @param  ?string  $only  The one run id to read; null for every one.
     * @return list<QueueFact>
     */
    private function failedRuns(CarbonImmutable $since, ?string $only): array
    {
        $query = $this->store->table(WorkingTable::SchedulerRuns)->where('status', 'failed')
            ->where('ended_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->whereNotExists(static function (Builder $later): void {
                $later->selectRaw('1')->from('scheduler_runs AS later')
                    ->whereColumn('later.job', 'scheduler_runs.job')
                    ->whereRaw('later.scheduled_job_id IS NOT DISTINCT FROM scheduler_runs.scheduled_job_id')
                    ->where('later.status', 'succeeded')
                    ->whereColumn('later.started_at', '>', 'scheduler_runs.started_at');
            });
        if ($only !== null) {
            $query->where('public_id', $only);
        }
        $facts = [];
        foreach ($query->orderBy('id')->get(['public_id', 'ended_at']) as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::ScheduledJobRun, $id, null, CarbonImmutable::parse((string) $row->ended_at)->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The providers' faults since a moment.
     *
     * @param  CarbonImmutable  $since  The oldest a fault may be.
     * @param  ?string  $only  The one fault id to read; null for every one.
     * @return list<QueueFact>
     */
    private function providerFaults(CarbonImmutable $since, ?string $only): array
    {
        $query = $this->store->table(WorkingTable::ProviderFaults)->where('occurred_at', '>', $since->format('Y-m-d H:i:s.uP'));
        if ($only !== null) {
            $query->where('public_id', $only);
        }
        $facts = [];
        foreach ($query->orderBy('id')->get(['public_id', 'occurred_at']) as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::ProviderFault, $id, null, CarbonImmutable::parse((string) $row->occurred_at)->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The lines of the stored log at error since a moment that report no fault shown by its own record.
     *
     * @param  CarbonImmutable  $since  The oldest a line may be.
     * @param  ?string  $only  The one line id to read; null for every one.
     * @return list<QueueFact>
     */
    private function loggedErrors(CarbonImmutable $since, ?string $only): array
    {
        $query = $this->errors()->where('at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->where('context', 'not like', '%"'.ProviderFaults::LOGGED_FAULT_ID.'":%')
            ->where('context', 'not like', '%"'.self::SHOWN_AS.'":%');
        if ($only !== null) {
            $query->where('public_id', $only);
        }

        return $this->linesOf($query->orderBy('id')->get(['public_id', 'at'])->all());
    }

    /**
     * The newest line the backups' watch logged, while the backup is stale.
     *
     * @param  ?string  $only  The one line id to read; null for any.
     * @return list<QueueFact>
     */
    private function staleBackup(?string $only): array
    {
        if (! $this->backups->now()->stale) {
            return [];
        }
        $line = $this->errors()->where('context', 'like', '%"'.self::SHOWN_AS.'":"'.self::SHOWN_AS_STALE_BACKUP.'"%')
            ->orderByDesc('id')->first(['public_id', 'at']);
        if ($line === null || ($only !== null && $line->public_id !== $only)) {
            return [];
        }

        return $this->linesOf([$line]);
    }

    /**
     * The lines of the stored log at error.
     */
    private function errors(): Builder
    {
        return $this->store->table(WorkingTable::LogEntries)->where('level', LogLevel::Error->value);
    }

    /**
     * The items of some lines of the stored log.
     *
     * @param  array<array-key, object>  $rows  The lines' rows, with `public_id` and `at`.
     * @return list<QueueFact>
     */
    private function linesOf(array $rows): array
    {
        $facts = [];
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($row->public_id ?? ''));
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::LogEntry, $id, null, CarbonImmutable::parse((string) ($row->at ?? ''))->toDateTimeImmutable());
            }
        }

        return $facts;
    }
}
