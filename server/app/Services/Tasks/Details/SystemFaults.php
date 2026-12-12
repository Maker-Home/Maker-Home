<?php

declare(strict_types=1);

namespace App\Services\Tasks\Details;

use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PluginState;
use App\Enums\System\LogLevel;
use App\Enums\Tasks\TaskRecordType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Backups\BackupStatus;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\UnfitPluginReports;
use App\Services\JobQueue\StuckJobWatch;
use App\Services\Tasks\FaultGroups;
use App\Support\Backups\BackupState;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicId;
use App\Support\Tasks\FaultFingerprints;
use App\Support\Tasks\FaultOccurrence;
use App\Support\Tasks\FoldedFault;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The tasks of the system faults task list (docs/design.md QUE-2, QUE-3, LOG-5, OPS-36, R40, R107), read from
 * what each part already records. Each task is the group of the occurrences of one fault, by the
 * fingerprint they share ({@see FaultFingerprints}), folded by {@see FaultGroups}: it counts them since the
 * last resolution, names its newest as its record and says what the fault is, its title. Where a fault has
 * a fact that changes, an occurrence counts while the fact holds:
 *
 * - a job that failed for good, while its row is in Laravel's `failed_jobs`: it leaves when it is tried
 *   again; the jobs of one name that failed with one first line of failure are one task;
 * - a job a worker holds longer than the setting allows, while it is held ({@see StuckJobWatch::stuck()}),
 *   one task each;
 * - a delivery of a hook that failed and can still be replayed, as the hooks part answers it: it leaves
 *   when it is replayed, and when its subscription is removed; the deliveries to one subscription whose
 *   last answer had one status are one task;
 * - a backup gone stale, while {@see BackupStatus} says it is, as the newest line its watch logged about
 *   that staleness, which the watch logs again when the stored log holds none;
 * - a plugin in a state it is handed in that does not fit, or whose folder is not found, so is handed to
 *   nothing, while the registry says so, as the newest line reported about it ({@see UnfitPluginReports}),
 *   one task a plugin however often it is looked for.
 *
 * A plugin's fault and a line of the stored log at error have no fact that changes afterwards, so each task
 * of them leaves when a person resolves it, or by age, once its newest occurrence is older than the hours a
 * setting gives (R40); a fault that keeps happening stays. A plugin's faults of one type are one task, which
 * names its plugin. The lines of one fingerprint, kept with each line when it is written, are one task, and
 * the log lists them by it, so the task leads to the errors it is about. A run of a scheduled job that
 * failed is its error line: the one Laravel's handler writes for a built-in job that threw, the one the
 * scheduler's record writes for a command that ended with an error, or the runner's for a job a person
 * scheduled. A line that reports a fault this task list shows by its own record names that fault, so the
 * fault shows once: the error a plugin's fault logs ({@see PluginFaults::LOGGED_FAULT_ID}), and the lines
 * that carry {@see SHOWN_AS}, the report of each failed try of a queued job among them, whose task is the
 * job once it fails for good. A line that carries {@see NOT_AN_ITEM}, a task list's own post refused, is no
 * task at all.
 */
final readonly class SystemFaults implements TaskListReader
{
    /** The context field of a log line that reports a fault this task list shows by its own record. */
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
     * The context field of a line at error that is no task of this task list: a task list's own post that a place
     * refused, which, were it a task, a task list posting each task would post to the same place, be refused
     * and log again, run after run. The alert still says it.
     */
    public const string NOT_AN_ITEM = 'systemFaultNotAnItem';

    /** The longest a title is, in characters. */
    private const int TITLE_LENGTH = 160;

    /** The title of a job a worker holds too long. */
    private const string STUCK_TITLE = 'A background task is taking too long';

    /** The title of a task whose newest occurrence says nothing. */
    private const string UNTITLED = 'A fault';

    /**
     * @param  WorkingStore  $store  Reads the working tables the faults are in.
     * @param  SettingsReader  $settings  How long a fault without a changing fact stays.
     * @param  StuckJobWatch  $stuckJobs  Which jobs are held too long now.
     * @param  WebhookDeliveries  $deliveries  Which failed deliveries can still be replayed.
     * @param  BackupStatus  $backups  Whether the backup is stale now.
     * @param  PluginRegistry  $plugins  Which plugins in use do not fit now.
     * @param  UnfitPluginReports  $unfitReports  The line reported about each.
     * @param  ClockInterface  $clock  The time now.
     * @param  FaultGroups  $groups  Folds the occurrences into tasks.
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
        private FaultGroups $groups,
    ) {}

    /**
     * Every task in the task list now.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->read();
    }

    /**
     * How many tasks are in the task list now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->read());
    }

    /**
     * One task, while it is in the task list. The tasks are worked out from their occurrences, so the task list is
     * read to find it.
     *
     * @param  PublicId  $recordId  The task's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        foreach ($this->read() as $detail) {
            if ($detail->itemId()->value === $recordId->value) {
                return $detail;
            }
        }

        return null;
    }

    /**
     * Every task, each the group of the occurrences of one fingerprint, and the titles of the newest.
     *
     * @return list<TaskDetails>
     */
    private function read(): array
    {
        $age = max(1, $this->settings->integer(TaskSettingNames::FAULT_HOURS)) * 3600;
        $since = CarbonImmutable::instance($this->clock->now())->utc()->subSeconds($age);
        $failed = $this->failedJobs();
        $stuck = array_filter($this->stuckJobs(), static fn (FaultOccurrence $occurrence): bool => ! isset($failed['titles'][$occurrence->id]));
        $jobTitles = $failed['titles'] + array_fill_keys(array_map(static fn (FaultOccurrence $occurrence): string => $occurrence->id, $stuck), self::STUCK_TITLE);
        $deliveries = $this->failedDeliveries();
        $faults = $this->pluginFaults($since);
        $watched = [...$this->staleBackup(), ...$this->unfitPlugins()];
        $details = [];
        foreach ($this->groups->foldListed(TaskListKey::SystemFaults, TaskRecordType::JobQueueItem, [...$failed['occurrences'], ...array_values($stuck)], null, null) as $folded) {
            $details[] = $this->getTaskDetails(TaskRecordType::JobQueueItem, $folded, $jobTitles[$folded->newestId] ?? null);
        }
        foreach ($this->groups->foldListed(TaskListKey::SystemFaults, TaskRecordType::WebhookDelivery, $deliveries['occurrences'], null, null) as $folded) {
            $details[] = $this->getTaskDetails(TaskRecordType::WebhookDelivery, $folded, $deliveries['titles'][$folded->newestId] ?? null);
        }
        foreach ($this->groups->foldListed(TaskListKey::SystemFaults, TaskRecordType::PluginFault, $faults['occurrences'], $since, $age) as $folded) {
            $details[] = $this->getTaskDetails(TaskRecordType::PluginFault, $folded, $faults['titles'][$folded->newestId] ?? null, pluginId: $faults['plugins'][$folded->newestId] ?? null);
        }
        $lines = [];
        foreach ($this->loggedErrors($since, $age) as $folded) {
            $lines[] = [$folded, false, preg_match('/^[0-9a-f]{64}$/', $folded->group->fingerprint) === 1 ? $folded->group->fingerprint : null];
        }
        foreach ($this->groups->foldListed(TaskListKey::SystemFaults, TaskRecordType::LogEntry, array_values(array_map(static fn (array $line): FaultOccurrence => $line[0], $watched)), null, null) as $folded) {
            $lines[] = [$folded, $watched[$folded->newestId][1] ?? false, null];
        }
        $messages = $this->messagesOf(array_map(static fn (array $line): string => $line[0]->newestId, $lines));
        foreach ($lines as [$folded, $staleBackup, $logFingerprint]) {
            $details[] = $this->getTaskDetails(TaskRecordType::LogEntry, $folded, isset($messages[$folded->newestId]) ? self::title($messages[$folded->newestId]) : null, staleBackup: $staleBackup, logFingerprint: $logFingerprint);
        }

        return $details;
    }

    /**
     * The task a fold of occurrences makes.
     *
     * @param  TaskRecordType  $type  The type of record its occurrences are.
     * @param  FoldedFault  $folded  The fold.
     * @param  ?string  $title  What the fault is, from its newest occurrence.
     * @param  ?PublicId  $pluginId  The plugin a plugin's fault was at.
     * @param  bool  $staleBackup  Whether it is the backup watch's report that the backup is stale.
     * @param  ?string  $logFingerprint  For logged errors, the fingerprint the stored log keeps with their lines.
     */
    private function getTaskDetails(TaskRecordType $type, FoldedFault $folded, ?string $title, ?PublicId $pluginId = null, bool $staleBackup = false, ?string $logFingerprint = null): TaskDetails
    {
        $recordId = PublicId::fromText($folded->newestId);
        if (! $recordId instanceof PublicId) {
            throw new \LogicException('An occurrence of a system fault carries no public id.');
        }

        return new TaskDetails($type, $recordId, null, $folded->since, pluginId: $pluginId, staleBackup: $staleBackup, title: $title ?? self::UNTITLED, group: $folded->group, logFingerprint: $logFingerprint);
    }

    /**
     * The jobs that failed for good and carry the task list's facts, with what each is.
     *
     * @return array{occurrences: list<FaultOccurrence>, titles: array<string, string>}
     */
    private function failedJobs(): array
    {
        $occurrences = [];
        $titles = [];
        $rows = $this->store->table(WorkingTable::FailedJobs)->where('payload', 'like', '%'.QueuedJobDetails::opening().'%')->orderBy('id')->get(['id', 'payload', 'exception', 'failed_at']);
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            $job = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
            if ($job === null) {
                continue;
            }
            $id = PublicId::fromText($job->id);
            if (! $id instanceof PublicId) {
                continue;
            }
            $failure = self::failureWords((string) $row->exception);
            $at = CarbonImmutable::parse((string) $row->failed_at, 'UTC');
            $occurrences[] = new FaultOccurrence(FaultFingerprints::ofFailedJob($job->type, (string) $row->exception), (int) $row->id, $id->value, $at, $at);
            $titles[$id->value] = self::title(self::words($job->type).($failure === '' ? '' : ': '.$failure));
        }

        return ['occurrences' => $occurrences, 'titles' => $titles];
    }

    /**
     * The jobs a worker holds too long now, one task each.
     *
     * @return list<FaultOccurrence>
     */
    private function stuckJobs(): array
    {
        $occurrences = [];
        foreach ($this->stuckJobs->stuck() as $position => $stuck) {
            $occurrences[] = new FaultOccurrence(FaultFingerprints::ofOne('stuckJob', $stuck['id']->value), $position, $stuck['id']->value, $stuck['since'], $stuck['since']);
        }

        return $occurrences;
    }

    /**
     * The deliveries of hooks that stand failed and can still be replayed, with what each is.
     *
     * @return array{occurrences: list<FaultOccurrence>, titles: array<string, string>}
     */
    private function failedDeliveries(): array
    {
        $occurrences = [];
        $titles = [];
        foreach ($this->deliveries->replayableFailures() as $row) {
            $at = CarbonImmutable::parse($row->last_attempt_at ?? $row->updated_at);
            $status = $row->last_status === null ? null : (int) $row->last_status;
            $occurrences[] = new FaultOccurrence(FaultFingerprints::ofDelivery($row->subscription_public_id, $status), (int) $row->id, $row->public_id, $at, $at);
            $host = parse_url($row->address, PHP_URL_HOST);
            $titles[$row->public_id] = self::title('Delivery of '.$row->hook_name.' to '.(is_string($host) ? $host : 'its webhook').($status === null ? ' could not reach it' : ' answered '.$status));
        }

        return ['occurrences' => $occurrences, 'titles' => $titles];
    }

    /**
     * The plugins' faults since a moment, with what each is and its plugin.
     *
     * @param  CarbonImmutable  $since  The oldest a fault may be to count.
     * @return array{occurrences: list<FaultOccurrence>, titles: array<string, string>, plugins: array<string, PublicId>}
     */
    private function pluginFaults(CarbonImmutable $since): array
    {
        $fingerprints = $this->store->table(WorkingTable::PluginFaults)
            ->join('plugins', 'plugins.id', '=', 'plugin_faults.plugin_id')
            ->where('plugin_faults.occurred_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->distinct()->get(['plugins.id', 'plugin_faults.type']);
        $occurrences = [];
        $titles = [];
        $plugins = [];
        if ($fingerprints->isEmpty()) {
            return ['occurrences' => [], 'titles' => [], 'plugins' => []];
        }
        // Every fault of a plugin and a type that has one within the age, so a task's older faults count while it stays.
        $query = $this->store->table(WorkingTable::PluginFaults)->join('plugins', 'plugins.id', '=', 'plugin_faults.plugin_id')
            ->where(static function (Builder $rows) use ($fingerprints): void {
                foreach ($fingerprints as $pair) {
                    $rows->orWhere(static fn (Builder $one): Builder => $one->where('plugins.id', $pair->id)->where('plugin_faults.type', $pair->type));
                }
            });
        foreach ($query->orderBy('plugin_faults.id')->get(['plugin_faults.id', 'plugin_faults.public_id', 'plugin_faults.type', 'plugin_faults.summary', 'plugin_faults.occurred_at', 'plugins.public_id as plugin_public_id', 'plugins.name as plugin_name']) as $row) {
            $plugin = PublicId::fromText((string) $row->plugin_public_id);
            $at = CarbonImmutable::parse((string) $row->occurred_at);
            $occurrences[] = new FaultOccurrence(FaultFingerprints::ofPluginFault((string) $row->plugin_public_id, (string) $row->type), (int) $row->id, (string) $row->public_id, $at, $at);
            $titles[(string) $row->public_id] = self::title($row->plugin_name.': '.$row->summary);
            if ($plugin instanceof PublicId) {
                $plugins[(string) $row->public_id] = $plugin;
            }
        }

        return ['occurrences' => $occurrences, 'titles' => $titles, 'plugins' => $plugins];
    }

    /**
     * The groups of the lines of the stored log at error that report no fault shown by its own record, by
     * the fingerprint kept with each line: those with a line since a moment, each with every line of its
     * fingerprint. A line kept before lines had fingerprints is a group of its own.
     *
     * @param  CarbonImmutable  $since  The oldest a group's newest line may be.
     * @param  int  $age  The age, in seconds.
     * @return list<FoldedFault>
     */
    private function loggedErrors(CarbonImmutable $since, int $age): array
    {
        $stamp = $since->format('Y-m-d H:i:s.uP');
        $recent = $this->errorItems()->where('at', '>', $stamp);
        $fingerprints = array_values(array_map('strval', (clone $recent)->whereNotNull('fingerprint')->distinct()->pluck('fingerprint')->all()));
        $alone = array_values(array_map('strval', (clone $recent)->whereNull('fingerprint')->pluck('public_id')->all()));
        if ($fingerprints === [] && $alone === []) {
            return [];
        }
        $excluded = 'context NOT LIKE ? AND context NOT LIKE ? AND context NOT LIKE ?';
        $bindings = [LogLevel::Error->value, ...self::excludedContexts()];
        $ofFingerprints = 'false';
        if ($fingerprints !== []) {
            $ofFingerprints = 'fingerprint IN ('.implode(', ', array_fill(0, count($fingerprints), '?')).')';
            array_push($bindings, ...$fingerprints);
        }
        $bindings[] = $stamp;
        $source = 'SELECT COALESCE(fingerprint, public_id) AS fp, id AS ord, public_id, at AS first_at, at AS last_at, 1 AS weight FROM log_entries '
            ."WHERE level = ? AND {$excluded} AND ({$ofFingerprints} OR (fingerprint IS NULL AND at > ?))";

        return $this->groups->fold(TaskListKey::SystemFaults, TaskRecordType::LogEntry, $source, $bindings, [...$fingerprints, ...$alone], $since, $age);
    }

    /**
     * The messages of some lines of the stored log, by their ids.
     *
     * @param  list<string>  $ids  The lines' ids.
     * @return array<string, string>
     */
    private function messagesOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_map('strval', $this->store->table(WorkingTable::LogEntries)->whereIn('public_id', array_values(array_unique($ids)))->pluck('message', 'public_id')->all());
    }

    /**
     * The lines of the stored log at error that are tasks of their own fingerprint: none that reports a fault
     * shown by its own record, and none that is no task.
     */
    private function errorItems(): Builder
    {
        [$pluginFault, $shownAs, $notAnItem] = self::excludedContexts();

        return $this->errors()->where('context', 'not like', $pluginFault)->where('context', 'not like', $shownAs)->where('context', 'not like', $notAnItem);
    }

    /**
     * The patterns of the contexts of the lines that are no tasks of their own fingerprint.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function excludedContexts(): array
    {
        return ['%"'.PluginFaults::LOGGED_FAULT_ID.'":%', '%"'.self::SHOWN_AS.'":%', '%"'.self::NOT_AN_ITEM.'":%'];
    }

    /**
     * A title: the first line of a text, cut to the length a row shows.
     *
     * @param  string  $text  The text.
     */
    private static function title(string $text): string
    {
        $line = FaultFingerprints::firstLine($text);

        return mb_strlen($line) > self::TITLE_LENGTH ? mb_substr($line, 0, self::TITLE_LENGTH - 1).'…' : $line;
    }

    /**
     * What a failure Laravel kept says, from its first line, `Class: message in file:line`: the message alone.
     *
     * @param  string  $kept  The failure as Laravel keeps it.
     */
    private static function failureWords(string $kept): string
    {
        $line = FaultFingerprints::firstLine($kept);

        return preg_match('/^[A-Za-z0-9_\\\\]+: (.*) in \S+:\d+$/', $line, $parts) === 1 ? $parts[1] : $line;
    }

    /**
     * A job's type in words: `sendNotification` is "Send notification".
     *
     * @param  string  $type  The type.
     */
    private static function words(string $type): string
    {
        return ucfirst(strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $type)));
    }

    /**
     * The newest line the backups' watch logged, while the backup is stale, one task for that staleness.
     *
     * @return array<string, array{0: FaultOccurrence, 1: bool}> By the line's id, with whether it is the backup's.
     */
    private function staleBackup(): array
    {
        $state = $this->backups->now();
        if (! $state->stale) {
            return [];
        }
        $line = $this->staleBackupLines($state)->orderByDesc('id')->first(['id', 'public_id', 'at']);
        if ($line === null) {
            return [];
        }
        $at = CarbonImmutable::parse((string) $line->at);

        return [(string) $line->public_id => [new FaultOccurrence(FaultFingerprints::ofOne('staleBackup', self::staleBackupOf($state)), (int) $line->id, (string) $line->public_id, $at, $at), true]];
    }

    /**
     * The newest line reported about each plugin in a state it is handed in that does not fit now, one task
     * a plugin.
     *
     * @return array<string, array{0: FaultOccurrence, 1: bool}> By the line's id, with whether it is the backup's: never.
     */
    private function unfitPlugins(): array
    {
        $lines = [];
        foreach ($this->plugins->installed() as $plugin) {
            if ($plugin->unfit === null || $plugin->state !== PluginState::InUse) {
                continue;
            }
            $line = $this->unfitReports->newest($plugin->name());
            if ($line === null) {
                // The fact makes its own task: reported now, its line is the task from the next read on.
                $this->unfitReports->report($plugin);

                continue;
            }
            $lines[$plugin->name()] = $line;
        }
        // A plugin whose folder is gone is reported as the registry finds it, and its line is its task.
        foreach ($this->plugins->missing() as $missing) {
            $line = $this->unfitReports->newest($missing->name);
            if ($line !== null) {
                $lines[$missing->name] = $line;
            }
        }
        $occurrences = [];
        foreach ($lines as $name => $line) {
            $id = (string) ($line->public_id ?? '');
            $at = CarbonImmutable::parse((string) ($line->at ?? ''));
            $occurrences[$id] = [new FaultOccurrence(FaultFingerprints::ofOne('unfitPlugin', (string) $name), (int) ($line->id ?? 0), $id, $at, $at), false];
        }

        return $occurrences;
    }

    /**
     * Whether the stored log holds a line that reports the staleness of the backup as it stands: one the
     * watch logged naming the same last good backup, or none where there has been none. The watch asks
     * it before it reports, so a staleness whose line was never stored, or has been purged, is reported
     * again and is in the task list again.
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
}
