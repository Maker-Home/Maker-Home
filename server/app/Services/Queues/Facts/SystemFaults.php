<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginState;
use App\Enums\Queues\QueueRecordType;
use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Backups\BackupStatus;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\UnfitPluginReports;
use App\Services\JobQueue\StuckJobWatch;
use App\Support\Backups\BackupState;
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
 * - a backup gone stale, while {@see BackupStatus} says it is, as the newest line its watch logged about
 *   that staleness, which the watch logs again when the stored log holds none;
 * - a plugin in a state it is handed in that does not fit, or whose folder is not found, so is handed to
 *   nothing, while the registry says so, as the newest line reported about it ({@see UnfitPluginReports}),
 *   one item a plugin however often it is looked for.
 *
 * A plugin's fault and a line of the stored log at error have no fact that changes afterwards, so each
 * leaves by age, after the hours a setting gives (R40). A plugin's fault names its plugin, and the
 * backup watch's line says it is the watch's, so each leads to the screen where it is worked. A line of the stored log is
 * its item by the line's own id, which listLogEntries gives and takes as a filter, so the item leads to
 * the error it is about. A run of a scheduled job that failed is its error line: the one Laravel's
 * handler writes for a built-in job that threw, the one the scheduler's record writes for a command
 * that ended with an error, or the runner's for a job a person scheduled. A line that reports a fault
 * this queue shows by its own record names that fault, so the fault shows once: the error a plugin's
 * fault logs ({@see PluginFaults::LOGGED_FAULT_ID}), and the lines that carry {@see SHOWN_AS}, the
 * report of each failed try of a queued job among them, whose item is the job once it fails for good. A
 * line that carries {@see NOT_AN_ITEM}, a queue's own post refused, is no item at all.
 */
final readonly class SystemFaults implements QueueReader
{
    /** The context field of a log line that reports a fault this queue shows by its own record. */
    public const string SHOWN_AS = 'systemFaultShownAs';

    /** The fault a line reports: a job held too long, shown as the job. */
    public const string SHOWN_AS_STUCK_JOB = 'stuckJob';

    /** The fault a line reports: a backup gone stale, shown as the newest such line while it is stale. */
    public const string SHOWN_AS_STALE_BACKUP = 'staleBackup';

    /** The context field of a stale backup's report that says which staleness it is about. */
    public const string STALE_BACKUP_OF = 'staleBackupOf';

    /** The fault a line reports: one failed try of a queued job, shown as the job once it fails for good. */
    public const string SHOWN_AS_FAILED_JOB_TRY = 'failedJobTry';

    /** The fault a line reports: a plugin in use that does not fit, shown as its newest such line while it holds. */
    public const string SHOWN_AS_UNFIT_PLUGIN = 'unfitPlugin';

    /**
     * The context field of a line at error that is no item of this queue: a queue's own post that a place
     * refused, which, were it an item, a queue posting each item would post to the same place, be refused
     * and log again, run after run. The alert still says it.
     */
    public const string NOT_AN_ITEM = 'systemFaultNotAnItem';

    /**
     * @param  WorkingStore  $store  Reads the working tables the faults are in.
     * @param  SettingsReader  $settings  How long a fault without a changing fact stays.
     * @param  StuckJobWatch  $stuckJobs  Which jobs are held too long now.
     * @param  WebhookDeliveries  $deliveries  Which failed deliveries can still be replayed.
     * @param  BackupStatus  $backups  Whether the backup is stale now.
     * @param  PluginRegistry  $plugins  Which plugins in use do not fit now.
     * @param  UnfitPluginReports  $unfitReports  The line reported about each.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private SettingsReader $settings,
        private StuckJobWatch $stuckJobs,
        private WebhookDeliveries $deliveries,
        private BackupStatus $backups,
        private PluginRegistry $plugins,
        private UnfitPluginReports $unfitReports,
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
            ...$this->pluginFaults($since, $only),
            ...$this->loggedErrors($since, $only),
            ...$this->staleBackup($only),
            ...$this->unfitPlugins($only),
        ] as $fact) {
            $facts[$fact->type->value.':'.$fact->recordId->value] ??= $fact;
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
                $facts[] = new QueueFact(QueueRecordType::JobQueueItem, $id, null, CarbonImmutable::parse((string) $row->failed_at, 'UTC')->toDateTimeImmutable());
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
                $facts[] = new QueueFact(QueueRecordType::JobQueueItem, $stuck['id'], null, $stuck['since']->toDateTimeImmutable());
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
                $facts[] = new QueueFact(QueueRecordType::WebhookDelivery, $id, null, CarbonImmutable::parse($row->last_attempt_at ?? $row->updated_at)->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The plugins' faults since a moment.
     *
     * @param  CarbonImmutable  $since  The oldest a fault may be.
     * @param  ?string  $only  The one fault id to read; null for every one.
     * @return list<QueueFact>
     */
    private function pluginFaults(CarbonImmutable $since, ?string $only): array
    {
        $query = $this->store->table(WorkingTable::PluginFaults)
            ->join('plugins', 'plugins.id', '=', 'plugin_faults.plugin_id')
            ->where('plugin_faults.occurred_at', '>', $since->format('Y-m-d H:i:s.uP'));
        if ($only !== null) {
            $query->where('plugin_faults.public_id', $only);
        }
        $facts = [];
        foreach ($query->orderBy('plugin_faults.id')->get(['plugin_faults.public_id', 'plugin_faults.occurred_at', 'plugins.public_id as plugin_public_id']) as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            $plugin = PublicId::fromText((string) $row->plugin_public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordType::PluginFault, $id, null, CarbonImmutable::parse((string) $row->occurred_at)->toDateTimeImmutable(), pluginId: $plugin instanceof PublicId ? $plugin : null);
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
            ->where('context', 'not like', '%"'.PluginFaults::LOGGED_FAULT_ID.'":%')
            ->where('context', 'not like', '%"'.self::SHOWN_AS.'":%')
            ->where('context', 'not like', '%"'.self::NOT_AN_ITEM.'":%');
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
        $state = $this->backups->now();
        if (! $state->stale) {
            return [];
        }
        $line = $this->staleBackupLines($state)->orderByDesc('id')->first(['public_id', 'at']);
        if ($line === null || ($only !== null && $line->public_id !== $only)) {
            return [];
        }

        return $this->linesOf([$line], staleBackup: true);
    }

    /**
     * The newest line reported about each plugin in a state it is handed in that does not fit now.
     *
     * @param  ?string  $only  The one line id to read; null for any.
     * @return list<QueueFact>
     */
    private function unfitPlugins(?string $only): array
    {
        $lines = [];
        foreach ($this->plugins->installed() as $plugin) {
            if ($plugin->unfit === null || $plugin->state !== PluginState::InUse) {
                continue;
            }
            $line = $this->unfitReports->newest($plugin->name());
            if ($line === null) {
                // The fact makes its own item: reported now, its line is the item from the next read on.
                $this->unfitReports->report($plugin);
            }
            if ($line !== null && ($only === null || ($line->public_id ?? null) === $only)) {
                $lines[] = $line;
            }
        }
        // A plugin whose folder is gone is reported as the registry finds it, and its line is its item.
        foreach ($this->plugins->missing() as $missing) {
            $line = $this->unfitReports->newest($missing->name);
            if ($line !== null && ($only === null || ($line->public_id ?? null) === $only)) {
                $lines[] = $line;
            }
        }

        return $this->linesOf($lines);
    }

    /**
     * Whether the stored log holds a line that reports the staleness of the backup as it stands: one the
     * watch logged naming the same last good backup, or none where there has been none. The watch asks
     * it before it reports, so a staleness whose line was never stored, or has been purged, is reported
     * again and is in the queue again.
     *
     * @param  BackupState  $state  The backups now, stale.
     */
    public function hasStaleBackupLine(BackupState $state): bool
    {
        return $this->staleBackupLines($state)->exists();
    }

    /**
     * The lines of the stored log that report the staleness of the backup as it stands.
     *
     * @param  BackupState  $state  The backups now.
     */
    private function staleBackupLines(BackupState $state): Builder
    {
        return $this->errors()
            ->where('context', 'like', '%"'.self::SHOWN_AS.'":"'.self::SHOWN_AS_STALE_BACKUP.'"%')
            ->where('context', 'like', '%"'.self::STALE_BACKUP_OF.'":"'.self::staleBackupOf($state).'"%');
    }

    /**
     * Which staleness a report is about, as its line carries it in {@see STALE_BACKUP_OF}: the moment the
     * last good backup finished, or `none` where there has been none.
     *
     * @param  BackupState  $state  The backups now.
     */
    public static function staleBackupOf(BackupState $state): string
    {
        return $state->lastGoodBackup === null ? 'none' : CarbonImmutable::instance($state->lastGoodBackup->finishedAt)->utc()->format('Y-m-d\TH:i:s.u\Z');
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
     * @param  bool  $staleBackup  Whether they are the backup watch's report that the backup is stale.
     * @return list<QueueFact>
     */
    private function linesOf(array $rows, bool $staleBackup = false): array
    {
        $facts = [];
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($row->public_id ?? ''));
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordType::LogEntry, $id, null, CarbonImmutable::parse((string) ($row->at ?? ''))->toDateTimeImmutable(), staleBackup: $staleBackup);
            }
        }

        return $facts;
    }
}
