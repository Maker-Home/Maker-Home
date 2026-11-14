<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Queues\Facts\SystemFaults;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicId;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The watch on stuck jobs (docs/design.md section 5.5; docs/codingStandards.md, Watchdogs alert and
 * reclaim): a job a worker has held longer than a setting allows is reported, and nothing more. The watch
 * never runs the job, never restarts it and never takes it from its worker.
 *
 * The report is one log line at error, with the item's id, its kind and how long it has been held. The
 * system faults queue reads the held jobs themselves ({@see stuck()}), so a job is there while it is
 * stuck and not for the hours a logged error stays, and the line says so, which keeps it out of that
 * queue as an error of its own (LOG-5). The watch keeps no table of its own. Each holding of a job is reported once: the watch remembers it in Laravel's
 * cache for as long as a holding can last, so a job still stuck at the next tick is not reported again,
 * and one taken again later by another worker is a new holding.
 */
final readonly class StuckJobWatch
{
    /** The setting: the seconds a worker may hold a job before it is reported. */
    public const string STUCK_AFTER_SETTING = 'jobQueueStuckAfterSeconds';

    /** Its default: fifteen minutes, well past any job's time limit. */
    public const int DEFAULT_STUCK_AFTER_SECONDS = 900;

    /** How long a report is remembered, in seconds: a day. */
    private const int REMEMBERED_SECONDS = 86400;

    /**
     * @param  WorkingStore  $store  Reads the queue.
     * @param  SettingsReader  $settings  How long a job may be held.
     * @param  Cache  $cache  Remembers what was reported.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Where a report goes.
     */
    public function __construct(
        private WorkingStore $store,
        private SettingsReader $settings,
        private Cache $cache,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The jobs a worker holds now longer than the setting allows, each with the moment it became stuck:
     * the fact itself, which the system faults queue reads, so a job is there while it is held and leaves
     * when its worker lets it go. A job whose payload carries no item's facts has no id and is left out.
     *
     * @return list<array{id: PublicId, since: CarbonImmutable}>
     */
    public function stuck(): array
    {
        $limit = max(1, $this->settings->integer(self::STUCK_AFTER_SETTING));
        $stuck = [];
        foreach ($this->heldTooLong($limit) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $facts = is_array($payload) ? QueuedJobFacts::fromPayload($payload) : null;
            $id = $facts === null ? null : PublicId::fromText($facts->id);
            if ($id instanceof PublicId) {
                $stuck[] = ['id' => $id, 'since' => CarbonImmutable::createFromTimestampUTC((int) $row->reserved_at + $limit)];
            }
        }

        return $stuck;
    }

    /**
     * Report each job held too long that has not been reported.
     *
     * @return int How many were reported now.
     */
    public function check(): int
    {
        $now = CarbonImmutable::instance($this->clock->now())->getTimestamp();
        $limit = max(1, $this->settings->integer(self::STUCK_AFTER_SETTING));
        $reported = 0;
        foreach ($this->heldTooLong($limit) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $facts = is_array($payload) ? QueuedJobFacts::fromPayload($payload) : null;
            $name = 'jobQueue.stuck:'.($facts->id ?? 'row'.$row->id).':'.$row->reserved_at;
            if (! $this->cache->add($name, true, self::REMEMBERED_SECONDS)) {
                continue;
            }
            $kind = $facts->kind ?? QueuedJobFacts::kindOf(is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'unknown');
            $this->log->error('A job has been held by a worker longer than the setting allows', [
                'jobQueueItemId' => $facts?->id,
                'kind' => $kind,
                'queue' => (string) $row->queue,
                'attempts' => (int) $row->attempts,
                'heldSeconds' => $now - (int) $row->reserved_at,
                'allowedSeconds' => $limit,
                SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_STUCK_JOB,
                AlertHandler::ABOUT => 'job '.$kind,
            ]);
            $reported++;
        }

        return $reported;
    }

    /**
     * The rows of the jobs a worker holds now longer than a limit.
     *
     * @param  int  $limit  The seconds a job may be held.
     * @return list<object{id: int|string, queue: string, payload: string, attempts: int|string, reserved_at: int|string}>
     */
    private function heldTooLong(int $limit): array
    {
        $now = CarbonImmutable::instance($this->clock->now())->getTimestamp();

        /** @var list<object{id: int|string, queue: string, payload: string, attempts: int|string, reserved_at: int|string}> */
        return $this->store->table(WorkingTable::Jobs)
            ->whereNotNull('reserved_at')->where('reserved_at', '<=', $now - $limit)
            ->orderBy('id')->get(['id', 'queue', 'payload', 'attempts', 'reserved_at'])->all();
    }
}
