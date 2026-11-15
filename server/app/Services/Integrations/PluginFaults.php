<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\PluginFaultKind;
use App\Enums\LogContextKey;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The plugins' faults (docs/design.md INT-11, ADM-4): each time one threw, timed out or answered
 * nonsense at the boundary of its contract, in the working table `plugin_faults`.
 *
 * A fault is kept even when the operation or the job it happened in rolls back, through
 * {@see RollbackProofWrites}. Each one is also logged at error, which raises the alert and reaches the
 * system faults queue (LOG-5) once, as the fault, since the line names it ({@see LOGGED_FAULT_ID}), with
 * the plugin's name, the action, the kind and the summary, and never anything the call carried. The
 * action, what the plugin was asked to do, is a name of code and is kept in a field of its own; the
 * summary holds the words alone (D204). Faults are purged by age, a setting; the recent ones are those
 * of the last day.
 */
final readonly class PluginFaults
{
    /** How far back a fault is recent, in hours. */
    public const int RECENT_HOURS = 24;

    /**
     * The field of the error line that names the fault it is the line of, so the system faults queue
     * shows a fault once, as the fault, and not again as the error it logged.
     */
    public const string LOGGED_FAULT_ID = 'pluginFaultId';

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  RollbackProofWrites  $outlasting  Keeps a fault through a rollback.
     * @param  PublicIdGenerator  $ids  Each fault's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  Repository  $context  Laravel's Context, which holds the request id.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private WorkingStore $store,
        private RollbackProofWrites $outlasting,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private CursorPager $pager,
        private Repository $context,
        private LoggerInterface $log,
    ) {}

    /**
     * Record a fault.
     *
     * @param  InstalledPlugin  $plugin  The plugin that faulted.
     * @param  string  $action  What it was asked to do, as `<capability>.<call>`: a name of code, kept in a
     *                          field of its own and never written into the summary.
     * @param  PluginFaultKind  $kind  How it faulted.
     * @param  string  $summary  What happened, in words that carry no secret and nothing of a call.
     */
    public function record(InstalledPlugin $plugin, string $action, PluginFaultKind $kind, string $summary): void
    {
        $logged = ['plugin' => $plugin->name(), AlertHandler::ABOUT => 'plugin '.$plugin->name(), 'action' => $action, 'kind' => $kind->value, 'summary' => $summary];
        if ($plugin->recordId === null) {
            $this->log->error('Plugin fault', $logged);

            return;
        }
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $faultId = $this->ids->next()->value;
        $this->log->error('Plugin fault', [...$logged, self::LOGGED_FAULT_ID => $faultId]);
        $row = [
            'public_id' => $faultId,
            'plugin_id' => $plugin->recordId,
            'kind' => $kind->value,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 1000),
            'request_id' => is_string($requestId) ? $requestId : null,
            'occurred_at' => self::stamp($this->now()),
        ];
        $this->outlasting->write(function () use ($row): void {
            $this->store->write(WorkingTable::PluginFaults, static fn (Builder $table): bool => $table->insert($row));
        });
    }

    /**
     * One page of a plugin's faults, the newest first.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal Each row with `public_id`, `kind`, `action`, `summary`, `request_id` and
     *                                 `occurred_at`; a refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(InstalledPlugin $plugin, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::PluginFaults)
            ->select(['id', 'public_id', 'kind', 'action', 'summary', 'request_id', 'occurred_at'])
            ->where('plugin_id', $plugin->recordId ?? 0)
            ->orderByDesc('id');

        /** @var Page<\stdClass>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * How many recent faults each plugin has, by its record's row key; a plugin with none is not here.
     *
     * @return array<int, int>
     */
    public function recentCounts(): array
    {
        $since = self::stamp($this->now()->subHours(self::RECENT_HOURS));
        $counts = [];
        foreach ($this->store->table(WorkingTable::PluginFaults)->selectRaw('plugin_id, count(*) AS faults')
            ->where('occurred_at', '>', $since)->groupBy('plugin_id')->get() as $row) {
            $counts[(int) $row->plugin_id] = (int) $row->faults;
        }

        return $counts;
    }

    /**
     * Remove the faults older than a number of days.
     *
     * @param  int  $keepDays  How many days a fault is kept.
     * @return int How many went.
     *
     * @throws \InvalidArgumentException When the days are fewer than one.
     */
    public function purge(int $keepDays): int
    {
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('Plugin faults are kept for a day at least.');
        }
        $before = self::stamp($this->now()->subDays($keepDays));

        return $this->store->write(WorkingTable::PluginFaults, static fn (Builder $table): int => $table->where('occurred_at', '<', $before)->delete());
    }

    /**
     * A moment as the database is given it: with its microseconds and its offset.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private static function stamp(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
