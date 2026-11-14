<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\ProviderFaultKind;
use App\Enums\LogContextKey;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The providers' faults (docs/design.md INT-11, ADM-4): each time one threw, timed out or answered
 * nonsense at the boundary of its contract, in the working table `provider_faults`.
 *
 * A fault is kept even when the operation or the job it happened in rolls back, through
 * {@see RollbackProofWrites}. Each one is also logged at error, which raises the alert and reaches the
 * system faults queue (LOG-5) once, as the fault, since the line names it ({@see LOGGED_FAULT_ID}), with
 * the provider's name, the action, the kind and the summary, and never
 * anything the call carried. Faults are purged by age, a setting; the recent ones are those of the last
 * day.
 */
final readonly class ProviderFaults
{
    /** How far back a fault is recent, in hours. */
    public const int RECENT_HOURS = 24;

    /**
     * The field of the error line that names the fault it is the line of, so the system faults queue
     * shows a fault once, as the fault, and not again as the error it logged.
     */
    public const string LOGGED_FAULT_ID = 'providerFaultId';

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
     * @param  InstalledProvider  $provider  The provider that faulted.
     * @param  string  $action  What it was asked to do: its capability and the method.
     * @param  ProviderFaultKind  $kind  How it faulted.
     * @param  string  $summary  What happened, in words that carry no secret and nothing of a call.
     */
    public function record(InstalledProvider $provider, string $action, ProviderFaultKind $kind, string $summary): void
    {
        $logged = ['provider' => $provider->name(), AlertHandler::ABOUT => 'provider '.$provider->name(), 'action' => $action, 'kind' => $kind->value, 'summary' => $summary];
        if ($provider->recordId === null) {
            $this->log->error('Provider fault', $logged);

            return;
        }
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $faultId = $this->ids->next()->value;
        $this->log->error('Provider fault', [...$logged, self::LOGGED_FAULT_ID => $faultId]);
        $row = [
            'public_id' => $faultId,
            'provider_id' => $provider->recordId,
            'kind' => $kind->value,
            'summary' => mb_substr($action.': '.$summary, 0, 1000),
            'request_id' => is_string($requestId) ? $requestId : null,
            'occurred_at' => self::stamp($this->now()),
        ];
        $this->outlasting->write(function () use ($row): void {
            $this->store->write(WorkingTable::ProviderFaults, static fn (Builder $table): bool => $table->insert($row));
        });
    }

    /**
     * One page of a provider's faults, the newest first.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal Each row with `public_id`, `kind`, `summary`, `request_id` and
     *                                 `occurred_at`; a refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(InstalledProvider $provider, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::ProviderFaults)
            ->select(['id', 'public_id', 'kind', 'summary', 'request_id', 'occurred_at'])
            ->where('provider_id', $provider->recordId ?? 0)
            ->orderByDesc('id');

        /** @var Page<\stdClass>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * How many recent faults each provider has, by its record's row key; a provider with none is not here.
     *
     * @return array<int, int>
     */
    public function recentCounts(): array
    {
        $since = self::stamp($this->now()->subHours(self::RECENT_HOURS));
        $counts = [];
        foreach ($this->store->table(WorkingTable::ProviderFaults)->selectRaw('provider_id, count(*) AS faults')
            ->where('occurred_at', '>', $since)->groupBy('provider_id')->get() as $row) {
            $counts[(int) $row->provider_id] = (int) $row->faults;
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
            throw new \InvalidArgumentException('Provider faults are kept for a day at least.');
        }
        $before = self::stamp($this->now()->subDays($keepDays));

        return $this->store->write(WorkingTable::ProviderFaults, static fn (Builder $table): int => $table->where('occurred_at', '<', $before)->delete());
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
