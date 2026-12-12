<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicId;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The watch on stuck jobs (docs/design.md section 5.5, R86; docs/codingStandards.md, Watchdogs alert and
 * reclaim): a job a worker has held longer than it may is reported, and nothing more. A job may be held
 * for the setting's seconds, or, for a job whose own time limit is longer, such as an import run, for
 * that limit and the grace a worker takes to stop a job that ran over, as the health address judges a
 * claim ({@see JobQueueItems::oldestUntakenSince()}): a run working within its limit is not stuck, and
 * one killed is reported once it is past it. The watch
 * never runs the job, never restarts it and never takes it from its worker.
 *
 * The report is one log line at error, with the item's id, its type and how long it has been held. The
 * system faults list reads the held jobs themselves ({@see stuck()}), so a job is there while it is
 * stuck and not for the hours a logged error stays, and the line says so, which keeps it out of that
 * queue as an error of its own (LOG-5). The watch keeps no table of its own. Each holding of a job is reported once: the watch remembers it in Laravel's
 * cache for as long as a holding can last, so a job still stuck at the next tick is not reported again,
 * and one taken again later by another worker is a new holding.
 */
final readonly class StuckJobWatch
{
    /** The setting: the seconds a worker may hold a job before it is reported, unless the job's own limit is longer. */
    public const string STUCK_AFTER_SETTING = 'jobQueueStuckAfterSeconds';

    /** Its default: fifteen minutes, well past the limit of any job but an import run, which declares its own. */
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
     * The jobs a worker holds now longer than they may be held, each with the moment it became stuck:
     * the fact itself, which the system faults list reads, so a job is there while it is held and leaves
     * when its worker lets it go. A job whose payload carries no item's facts has no id and is left out.
     *
     * @return list<array{id: PublicId, since: CarbonImmutable}>
     */
    public function stuck(): array
    {
        $stuck = [];
        foreach ($this->heldTooLong() as [$row, $allowed]) {
            $payload = json_decode((string) $row->payload, true);
            $details = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
            $id = $details === null ? null : PublicId::fromText($details->id);
            if ($id instanceof PublicId) {
                $stuck[] = ['id' => $id, 'since' => CarbonImmutable::createFromTimestampUTC((int) $row->reserved_at + $allowed)];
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
        $reported = 0;
        foreach ($this->heldTooLong() as [$row, $allowed]) {
            $payload = json_decode((string) $row->payload, true);
            $details = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
            $name = 'jobQueue.stuck:'.($details->id ?? 'row'.$row->id).':'.$row->reserved_at;
            if (! $this->cache->add($name, true, self::REMEMBERED_SECONDS)) {
                continue;
            }
            $type = $details->type ?? QueuedJobDetails::typeOf(is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'unknown');
            $this->log->error('A job has been held by a worker longer than it may be', [
                'jobQueueItemId' => $details?->id,
                'type' => $type,
                'queue' => (string) $row->queue,
                'attempts' => (int) $row->attempts,
                'heldSeconds' => $now - (int) $row->reserved_at,
                'allowedSeconds' => $allowed,
                SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_STUCK_JOB,
                AlertHandler::ABOUT => 'job '.$type,
            ]);
            $reported++;
        }

        return $reported;
    }

    /**
     * The rows of the jobs a worker holds now longer than it may, each with the seconds it may be held.
     *
     * @return list<array{0: object{id: int|string, queue: string, payload: string, attempts: int|string, reserved_at: int|string}, 1: int}>
     */
    private function heldTooLong(): array
    {
        $now = CarbonImmutable::instance($this->clock->now())->getTimestamp();
        $setting = max(1, $this->settings->integer(self::STUCK_AFTER_SETTING));
        /** @var list<object{id: int|string, queue: string, payload: string, attempts: int|string, reserved_at: int|string}> $rows */
        $rows = $this->store->table(WorkingTable::Jobs)
            ->whereNotNull('reserved_at')->where('reserved_at', '<=', $now - $setting)
            ->orderBy('id')->get(['id', 'queue', 'payload', 'attempts', 'reserved_at'])->all();
        $held = [];
        foreach ($rows as $row) {
            $allowed = max($setting, self::ownLimit((string) $row->payload));
            if ((int) $row->reserved_at <= $now - $allowed) {
                $held[] = [$row, $allowed];
            }
        }

        return $held;
    }

    /**
     * How long a job may be held by its own time limit: the limit its payload names and the grace a
     * worker takes to stop a job that ran over; 0 for a job that names none, which the worker's own limit,
     * under the setting, bounds.
     *
     * @param  string  $payload  The job's payload, as the queue stores it.
     */
    private static function ownLimit(string $payload): int
    {
        $decoded = json_decode($payload, true);
        $timeout = is_array($decoded) && is_int($decoded['timeout'] ?? null) ? $decoded['timeout'] : 0;

        return $timeout > 0 ? $timeout + JobQueueItems::CLAIM_GRACE_SECONDS : 0;
    }
}
