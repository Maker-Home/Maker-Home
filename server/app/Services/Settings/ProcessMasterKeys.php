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
 * loop, naming the queue connection it drains, and the scheduler at each tick. A row is one machine's
 * process of one type (a container, where each service is one), so a worker that starts again after its
 * set number of jobs and the scheduler's tick of each minute keep one row.
 *
 * A worker says its key only between jobs, so a row is counted for as long as its connection could still
 * hand a claimed job on to another worker (its `retry_after`), and a report's interval beyond that: a
 * worker in an hour's import run is still counted. The scheduler names no connection and is counted for
 * the default connection's time; a connection this process does not know is counted for the longest of
 * all. A row is kept until it ages out, whether its process stopped or not: a stopped container keeps
 * the environment it was made with, and a worker gone quiet a moment ago may be started again as it was.
 * Writing its row also removes the rows that have aged out. While the table's migration has not run, a
 * report writes nothing and a read answers that there is no table, which the one-off never reads as
 * every process checked.
 */
final class ProcessMasterKeys
{
    /** How often a running process says again which key it holds. */
    public const int REPORT_SECONDS = 60;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** @var array<string, \DateTimeImmutable> When this process last said which key it holds, by its type. */
    private array $reportedAt = [];

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  The master key this process holds.
     * @param  ClockInterface  $clock  The time.
     * @param  string  $machine  The name of the machine this process runs on: in a container, the container's.
     * @param  array<string, int>  $handOnSeconds  Each queue connection's `retry_after`, by its name: the
     *                                             seconds after which it hands a claimed job to another worker.
     * @param  string  $defaultConnection  The connection a process that names none is counted by: the scheduler's.
     * @param  bool  $reports  Whether this process says its key: never in a test run, whose scheduler's
     *                         ticks are a test's and would be read by the next test as a process running.
     */
    public function __construct(
        private readonly WorkingStore $working,
        private readonly Keyring $keyring,
        private readonly ClockInterface $clock,
        private readonly string $machine,
        private readonly array $handOnSeconds,
        private readonly string $defaultConnection,
        private readonly bool $reports = true,
    ) {}

    /**
     * How long a process is counted after it was last heard from: its connection's `retry_after` and a
     * report's interval.
     *
     * @param  ?string  $connection  The queue connection it drains; null for one that names none, the scheduler.
     * @return int Seconds; for a connection this process does not know, the longest of any it knows.
     */
    public function countedForSeconds(?string $connection): int
    {
        $handOn = $this->handOnSeconds[$connection ?? $this->defaultConnection] ?? $this->longestHandOn();

        return $handOn + self::REPORT_SECONDS;
    }

    /**
     * The longest `retry_after` of any connection this process knows, for a connection it does not.
     */
    private function longestHandOn(): int
    {
        return $this->handOnSeconds === [] ? 0 : max($this->handOnSeconds);
    }

    /**
     * Say which master key this process holds, unless it said so within {@see REPORT_SECONDS} or it says
     * nothing, and remove the rows of processes that have aged out.
     *
     * @param  string  $type  What the process is: `worker` or `scheduler`.
     * @param  ?string  $connection  The queue connection a worker drains; null for the scheduler.
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function report(string $type, ?string $connection = null): void
    {
        if (! $this->reports) {
            return;
        }
        $now = $this->clock->now();
        $last = $this->reportedAt[$type] ?? null;
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::REPORT_SECONDS) {
            return;
        }
        $row = ['process' => $this->processName($type), 'type' => $type, 'connection' => $connection, 'master_version' => $this->keyring->currentMasterVersion(), 'seen_at' => self::stamp($now)];
        $agedOut = $this->agedOut($now);
        $this->untilMigrated(fn (): int => $this->working->write(WorkingTable::ProcessMasterKeys, static function (Builder $table) use ($row, $agedOut): int {
            (clone $table)->where($agedOut)->delete();

            return $table->upsert([$row], ['process'], ['type', 'connection', 'master_version', 'seen_at']);
        }));
        $this->reportedAt[$type] = $now;
    }

    /**
     * The condition a row has aged out by, at a moment: each connection's rows last heard from before its
     * own time, the scheduler's before the default connection's, and those of a connection not known here
     * before the longest.
     *
     * @param  \DateTimeImmutable  $now  The moment.
     * @return \Closure(Builder): void
     */
    private function agedOut(\DateTimeImmutable $now): \Closure
    {
        $before = fn (?string $connection): string => self::stamp($now->sub(new \DateInterval('PT'.$this->countedForSeconds($connection).'S')));
        $byConnection = [];
        foreach (array_keys($this->handOnSeconds) as $connection) {
            $byConnection[$connection] = $before($connection);
        }
        $scheduler = $before(null);
        $longest = self::stamp($now->sub(new \DateInterval('PT'.($this->longestHandOn() + self::REPORT_SECONDS).'S')));

        return static function (Builder $gone) use ($byConnection, $scheduler, $longest): void {
            $gone->orWhere(static fn (Builder $row): Builder => $row->whereNull('connection')->where('seen_at', '<', $scheduler));
            foreach ($byConnection as $connection => $at) {
                $gone->orWhere(static fn (Builder $row): Builder => $row->where('connection', $connection)->where('seen_at', '<', $at));
            }
            $gone->orWhere(static fn (Builder $row): Builder => $row->whereNotNull('connection')->whereNotIn('connection', array_keys($byConnection))->where('seen_at', '<', $longest));
        };
    }

    /**
     * Every process still counted, each with the master key it last said, oldest report first: null when
     * the table does not exist, which says nothing of any process.
     *
     * @return ?list<ProcessMasterKey>
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function heard(): ?array
    {
        $rows = $this->untilMigrated(fn (): array => $this->working->table(WorkingTable::ProcessMasterKeys)
            ->orderBy('seen_at')->orderBy('process')->get(['process', 'type', 'connection', 'master_version', 'seen_at'])->all());
        if ($rows === null) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        $heard = [];
        foreach ($rows as $row) {
            /** @var object{process: string, type: string, connection: ?string, master_version: int|string, seen_at: string} $row */
            $process = new ProcessMasterKey((string) $row->process, (string) $row->type, (int) $row->master_version, new \DateTimeImmutable((string) $row->seen_at), $row->connection === null ? null : (string) $row->connection);
            if ($now - $process->seenAt->getTimestamp() <= $this->countedForSeconds($process->connection)) {
                $heard[] = $process;
            }
        }

        return $heard;
    }

    /**
     * The processes still counted whose master key is not the one given, oldest report first; none when
     * the table does not exist.
     *
     * @param  int  $masterVersion  The version every process should be on.
     * @return list<ProcessMasterKey>
     *
     * @throws QueryException When the database fails, but for the table not existing yet.
     */
    public function onAnotherKey(int $masterVersion): array
    {
        return array_values(array_filter($this->heard() ?? [], static fn (ProcessMasterKey $process): bool => $process->masterVersion !== $masterVersion));
    }

    /**
     * The row's name for a process of one type on this machine.
     *
     * @param  string  $type  What the process is.
     */
    private function processName(string $type): string
    {
        return $this->machine.' '.$type;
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
