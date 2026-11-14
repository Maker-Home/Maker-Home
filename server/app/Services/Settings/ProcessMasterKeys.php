<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Secrets\Keyring;
use App\Support\Settings\ProcessMasterKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * Which master key each running worker and scheduler process encrypts under (docs/design.md SEC-64,
 * R214), the working table `process_master_keys`.
 *
 * `mh oneoff reencrypt-secrets` runs in the server's own container, so the version it checks is that
 * container's, which its web server shares. A worker or a scheduler is a container of its own, and one
 * that was not made again from the changed environment still encrypts under the old key: what it writes
 * after the last walk can no longer be read once the old key leaves. So each of those processes says here
 * which key it holds, as it runs and at most once a {@see REPORT_SECONDS}: a worker on each turn of its
 * loop, removing its row when it stops, and the scheduler at each tick. A row is one machine's process of
 * one kind (a container, where each service is one), so a worker that starts again after its set number
 * of jobs and the scheduler's tick of each minute keep one row. The one-off reads the processes heard
 * from within the queue's time for a claimed job, which is longer than any job runs, so a worker busy
 * with the longest job is still counted.
 *
 * Writing its row also removes the rows of processes not heard from in that time, those killed without
 * stopping, so the table holds about the processes running. While the table's migration has not run, a
 * report writes nothing and the one-off reads no process.
 */
final class ProcessMasterKeys
{
    /** How often a running process says again which key it holds. */
    public const int REPORT_SECONDS = 60;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** @var array<string, \DateTimeImmutable> When this process last said which key it holds, by its kind. */
    private array $reportedAt = [];

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  The master key this process holds.
     * @param  ClockInterface  $clock  The time.
     * @param  string  $machine  The name of the machine this process runs on: in a container, the container's.
     * @param  int  $heardWithinSeconds  How long a process is counted as running after it was last heard
     *                                   from: the queue's time for a claimed job and a report's interval.
     * @param  bool  $reports  Whether this process says its key: never in a test run, whose scheduler's
     *                         ticks are a test's and would be read by the next test as a process running.
     */
    public function __construct(
        private readonly WorkingStore $working,
        private readonly Keyring $keyring,
        private readonly ClockInterface $clock,
        private readonly string $machine,
        private readonly int $heardWithinSeconds,
        private readonly bool $reports = true,
    ) {}

    /**
     * Say which master key this process holds, unless it said so within {@see REPORT_SECONDS} or it says
     * nothing, and remove the rows of processes not heard from in the time they are counted for.
     *
     * @param  string  $kind  What the process is: `worker` or `scheduler`.
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function report(string $kind): void
    {
        if (! $this->reports) {
            return;
        }
        $now = $this->clock->now();
        $last = $this->reportedAt[$kind] ?? null;
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::REPORT_SECONDS) {
            return;
        }
        $row = ['process' => $this->processName($kind), 'kind' => $kind, 'master_version' => $this->keyring->currentMasterVersion(), 'seen_at' => self::stamp($now)];
        $gone = self::stamp($now->sub(new \DateInterval('PT'.$this->heardWithinSeconds.'S')));
        $this->untilMigrated(fn (): int => $this->working->write(WorkingTable::ProcessMasterKeys, static function (Builder $table) use ($row, $gone): int {
            (clone $table)->where('seen_at', '<', $gone)->delete();

            return $table->upsert([$row], ['process'], ['kind', 'master_version', 'seen_at']);
        }));
        $this->reportedAt[$kind] = $now;
    }

    /**
     * Remove this process's row, as it stops.
     *
     * @param  string  $kind  What the process is.
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function stopped(string $kind): void
    {
        $process = $this->processName($kind);
        $this->untilMigrated(fn (): int => $this->working->write(WorkingTable::ProcessMasterKeys, static fn (Builder $table): int => $table->where('process', $process)->delete()));
        unset($this->reportedAt[$kind]);
    }

    /**
     * The row's name for a process of one kind on this machine.
     *
     * @param  string  $kind  What the process is.
     */
    private function processName(string $kind): string
    {
        return $this->machine.' '.$kind;
    }

    /**
     * The processes heard from within the time they are counted for whose master key is not the one
     * given, oldest report first.
     *
     * @param  int  $masterVersion  The version every process should be on.
     * @return list<ProcessMasterKey>
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function onAnotherKey(int $masterVersion): array
    {
        $since = self::stamp($this->clock->now()->sub(new \DateInterval('PT'.$this->heardWithinSeconds.'S')));
        $rows = $this->untilMigrated(fn (): array => $this->working->table(WorkingTable::ProcessMasterKeys)
            ->where('seen_at', '>=', $since)->where('master_version', '<>', $masterVersion)
            ->orderBy('seen_at')->orderBy('process')->get(['process', 'kind', 'master_version', 'seen_at'])->all()) ?? [];

        return array_values(array_map(static function (object $row): ProcessMasterKey {
            /** @var object{process: string, kind: string, master_version: int|string, seen_at: string} $row */
            return new ProcessMasterKey((string) $row->process, (string) $row->kind, (int) $row->master_version, new \DateTimeImmutable((string) $row->seen_at));
        }, $rows));
    }

    /**
     * Run a statement on the table, or nothing while its migration has not run.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The statement.
     * @return ?TResult Null when the table does not exist yet.
     *
     * @throws QueryException When the database fails otherwise.
     */
    private function untilMigrated(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $failed) {
            if ($failed->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }
            throw $failed;
        }
    }

    /**
     * A moment as the table keeps it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private static function stamp(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }
}
