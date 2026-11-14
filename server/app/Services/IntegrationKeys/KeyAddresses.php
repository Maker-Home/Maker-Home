<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityEvents;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\IpAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Where each integration key calls from (docs/design.md SEC-28, API-22): the one place a key's addresses
 * and its calls are counted, in the working table `key_addresses`, and where a key calling from an
 * address it has not called from before raises a security event of its own kind.
 *
 * An address is kept as a rate limit counts it (SEC-7): an IPv4 address as it is, an IPv6 one by its
 * /64, so a host that moves inside its own network is not new. Each call adds one to its key's row for
 * that address and that UTC day, which keeps the count of calls for each key and day that the alert on
 * a volume far from a key's norm reads. The first address a key ever calls from is recorded and
 * raises nothing. Whether a key called before is read under a lock on the key, taken once its new row is
 * written, so of two first calls at once from two addresses the later sees the earlier and raises its
 * event, and neither address is ever seen without one. While the table's migration is pending nothing is
 * counted, so a key still works.
 *
 * An address a key has not called from within the days a setting says
 * ({@see IntegrationKeySettings::ADDRESS_KEEP_DAYS}) is forgotten (SEC-28, R136): a call from it
 * afterwards, by a key that has called before, is a call from a new address. It counts as seen only where
 * the key's newest earlier row for it is within those days. Each new address is written to the log at
 * warning, with the key's public id and the address. Rows older than those days are purged by the day
 * they count, but for two that are never purged: a key's newest rows before the days the alert on volume
 * still judges, so a key quiet for longer than the setting keeps rows is still one that called before and
 * its next run is judged against its last, and its rows of the first day it called, with the history it
 * has (R231). The same rows give the calls of each key and day that {@see KeyVolumes}
 * judges, which keeps them longer where it reads them.
 */
final readonly class KeyAddresses
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How long a new address waits for another new address of its key to be judged, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  WorkingStore  $store  Writes and reads the rows.
     * @param  SecurityEvents  $events  Counts a call from a new address.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How many days an address is remembered.
     * @param  LoggerInterface  $log  Where a new address is written.
     * @param  ConnectionInterface  $database  The one transaction of a new address's row and its event.
     * @param  NamedLock  $locks  Puts the new addresses of one key one after another.
     */
    public function __construct(
        private WorkingStore $store,
        private SecurityEvents $events,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private ConnectionInterface $database,
        private NamedLock $locks,
    ) {}

    /**
     * Count a call of a key from an address, and raise the security event when the key has called
     * before and not from there within the days an address is remembered. The row of a new address and
     * its event are one transaction, so an address is never seen without its event counted: where the
     * event cannot be counted the row goes with it, and the next call from there raises it.
     *
     * @param  IntegrationKey  $key  The live key that called.
     * @param  string  $calledFrom  The address it called from, as the API layer read the connection.
     * @return bool Whether the address is new for the key, and its event was raised.
     *
     * @throws QueryException When a write fails for any reason but a pending migration.
     */
    public function count(IntegrationKey $key, string $calledFrom): bool
    {
        $address = IpAddress::parse($calledFrom)?->countedAs() ?? $calledFrom;
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $day = $now->format('Y-m-d');
        $at = $now->format(self::MOMENT_FORMAT);
        $remembered = $now->startOfDay()->subDays(max(1, $this->settings->integer(IntegrationKeySettings::ADDRESS_KEEP_DAYS)))->format('Y-m-d');
        try {
            $isNew = $this->database->transaction(function () use ($key, $address, $day, $at, $remembered): bool {
                if ($this->addOne($key, $address, $day, $at)) {
                    return false;
                }
                $made = $this->store->statement(
                    WorkingTable::KeyAddresses,
                    'INSERT INTO key_addresses (integration_key_id, address, day, calls, first_at, last_at) VALUES (?, ?, ?, 1, ?, ?) '
                    .'ON CONFLICT (integration_key_id, address, day) DO NOTHING',
                    [$key->id, $address, $day, $at, $at],
                );
                if ($made === 0) {
                    $this->addOne($key, $address, $day, $at);

                    return false;
                }
                // Another new address of the key, written in a transaction not yet committed, is not seen
                // here: held one after the other, the later reads the earlier's row once it commits.
                if (! $this->locks->takeForTransaction('integrationKey.addresses.'.$key->id, self::LOCK_WAIT_SECONDS, $this->database)) {
                    $this->log->warning('A new address of an integration key was judged while another was still being judged', ['integrationKeyId' => $key->public_id, 'address' => $address]);
                }
                $rows = $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id);
                $seenHereLately = (clone $rows)->where('address', $address)->where('day', '<>', $day)->where('day', '>=', $remembered)->exists();
                $calledBefore = (clone $rows)->where(static fn (Builder $other): Builder => $other->where('address', '<>', $address)->orWhere('day', '<>', $day))->exists();
                if ($seenHereLately || ! $calledBefore) {
                    return false;
                }
                $this->events->countRefusal(SecurityEventKind::KeyNewAddress, $key->public_id.' '.$address);

                return true;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return false;
            }

            throw $exception;
        }
        if ($isNew) {
            $this->log->warning('An integration key called from a new address', ['integrationKeyId' => $key->public_id, 'address' => $address]);
        }

        return $isNew;
    }

    /**
     * The addresses a key has called from, as they are counted, in the order first seen.
     *
     * @param  IntegrationKey  $key  The key.
     * @return list<string>
     */
    public function of(IntegrationKey $key): array
    {
        $rows = $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id)
            ->groupBy('address')->orderByRaw('MIN(first_at)')->pluck('address')->all();

        return array_values(array_map(strval(...), $rows));
    }

    /**
     * How many calls a key made on a UTC day, from every address.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  \DateTimeInterface  $day  A moment on the day.
     */
    public function callsOn(IntegrationKey $key, \DateTimeInterface $day): int
    {
        return (int) $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id)
            ->where('day', CarbonImmutable::instance($day)->utc()->format('Y-m-d'))->sum('calls');
    }

    /**
     * The calls of every key that called on a UTC day, from every address, with what came before: for
     * each such key, its calls that day, the first day of its rows before it (`Y-m-d`, the day itself
     * when it has none), its calls in the days of the history, the days before it, with how many of
     * those days had a call, and its calls on the newest day before it that had a call, among the rows
     * kept, whether or not that day is in the history (0 when it has none).
     *
     * @param  \DateTimeInterface  $day  A moment on the day.
     * @param  int  $historyDays  How many days before it to add up; at least one.
     * @return list<array{keyRowId: int, calls: int, firstDay: string, earlierCalls: int, earlierDays: int, lastEarlierCalls: int}> In the order the keys were made.
     */
    public function dayWithHistory(\DateTimeInterface $day, int $historyDays): array
    {
        $judged = CarbonImmutable::instance($day)->utc()->startOfDay();
        $on = $judged->format('Y-m-d');
        $from = $judged->subDays(max(1, $historyDays))->format('Y-m-d');
        $rows = $this->store->table(WorkingTable::KeyAddresses)
            ->select('integration_key_id')
            ->selectRaw('SUM(calls) FILTER (WHERE day = ?) AS calls', [$on])
            ->selectRaw('MIN(day) FILTER (WHERE day < ?) AS first_day', [$on])
            ->selectRaw('COALESCE(SUM(calls) FILTER (WHERE day >= ? AND day < ?), 0) AS earlier_calls', [$from, $on])
            ->selectRaw('COUNT(DISTINCT day) FILTER (WHERE day >= ? AND day < ?) AS earlier_days', [$from, $on])
            ->selectRaw('(SELECT COALESCE(SUM(newest.calls), 0) FROM key_addresses AS newest WHERE newest.integration_key_id = key_addresses.integration_key_id '
                .'AND newest.day = (SELECT MAX(before.day) FROM key_addresses AS before WHERE before.integration_key_id = key_addresses.integration_key_id AND before.day < ?)) AS last_earlier_calls', [$on])
            ->where('day', '<=', $on)
            ->whereIn('integration_key_id', fn (Builder $called): Builder => $called->select('integration_key_id')->from(WorkingTable::KeyAddresses->value)->where('day', $on))
            ->groupBy('integration_key_id')->orderBy('integration_key_id')->get();
        $days = [];
        foreach ($rows as $row) {
            /** @var object{integration_key_id: int|string, calls: int|string, first_day: ?string, earlier_calls: int|string, earlier_days: int|string, last_earlier_calls: int|string} $row */
            $days[] = [
                'keyRowId' => (int) $row->integration_key_id,
                'calls' => (int) $row->calls,
                'firstDay' => $row->first_day ?? $on,
                'earlierCalls' => (int) $row->earlier_calls,
                'earlierDays' => (int) $row->earlier_days,
                'lastEarlierCalls' => (int) $row->last_earlier_calls,
            ];
        }

        return $days;
    }

    /**
     * Remove the rows of days more than some days before today (UTC), but for a key's rows of its first
     * day and of its newest day before the days the alert on volume still judges
     * ({@see KeyVolumes::CATCH_UP_DAYS}), which are kept for as long as the key is: so the last run of a
     * key quiet for longer than the keep days is still there when its next run is judged, whichever of
     * the two jobs comes first and however many runs of the alert are missed. Running it again removes
     * nothing more.
     *
     * @param  int  $keepDays  How many days a row is kept; at least one.
     * @return int How many rows went.
     *
     * @throws \InvalidArgumentException When the days are fewer than one.
     */
    public function purge(int $keepDays): int
    {
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('A key\'s addresses are kept for a day at least.');
        }
        $today = CarbonImmutable::instance($this->clock->now())->utc()->startOfDay();
        $before = $today->subDays($keepDays)->format('Y-m-d');
        $judgedFrom = $today->subDays(KeyVolumes::CATCH_UP_DAYS)->format('Y-m-d');

        $table = WorkingTable::KeyAddresses->value;

        return $this->store->write(WorkingTable::KeyAddresses, static fn (Builder $rows): int => $rows->where('day', '<', $before)
            ->whereExists(static fn (Builder $later): Builder => $later->selectRaw('1')->from($table.' AS later')
                ->whereColumn('later.integration_key_id', $table.'.integration_key_id')->whereColumn('later.day', '>', $table.'.day')
                ->where('later.day', '<', $judgedFrom))
            ->whereExists(static fn (Builder $earlier): Builder => $earlier->selectRaw('1')->from($table.' AS earlier')
                ->whereColumn('earlier.integration_key_id', $table.'.integration_key_id')->whereColumn('earlier.day', '<', $table.'.day'))
            ->delete());
    }

    /**
     * Add one to the row of a key, an address and a day, if it is there.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  string  $address  The address as counted.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  string  $at  The moment of the call.
     */
    private function addOne(IntegrationKey $key, string $address, string $day, string $at): bool
    {
        return $this->store->statement(
            WorkingTable::KeyAddresses,
            'UPDATE key_addresses SET calls = calls + 1, last_at = ? WHERE integration_key_id = ? AND address = ? AND day = ?',
            [$at, $key->id, $address, $day],
        ) === 1;
    }
}
