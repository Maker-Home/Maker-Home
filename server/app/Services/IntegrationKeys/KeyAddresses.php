<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityEvents;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\IpAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * Where each integration key calls from (docs/design.md SEC-28, API-22): the one place a key's addresses
 * and its calls are counted, in the working table `key_addresses`, and where a key calling from an
 * address it has not called from before raises a security event of its own kind.
 *
 * An address is kept as a rate limit counts it (SEC-7): an IPv4 address as it is, an IPv6 one by its
 * /64, so a host that moves inside its own network is not new. Each call adds one to its key's row for
 * that address and that UTC day, which keeps the count of calls for each key and day that the alert on
 * a volume far from a key's norm reads. The first address a key ever calls from is recorded and
 * raises nothing. While the table's migration is pending nothing is counted, so a key still works.
 *
 * Rows are kept for the days a setting says and then purged by the day they count
 * ({@see IntegrationKeySettings::ADDRESS_KEEP_DAYS}), but for two that are never purged: a key's newest
 * row for each address, so an address it has called from is never new again however long it was quiet,
 * and its rows of the first day it called, so a key quiet for longer than the setting keeps rows is
 * still one that called before, with the history it has. The same rows give the calls of each key and
 * day that {@see KeyVolumes} judges.
 */
final readonly class KeyAddresses
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the rows.
     * @param  SecurityEvents  $events  Counts a call from a new address.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private SecurityEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * Count a call of a key from an address, and raise the security event when the key has called
     * before and never from there.
     *
     * @param  IntegrationKey  $key  The live key that called.
     * @param  string  $calledFrom  The address it called from, as the API layer read the connection.
     *
     * @throws QueryException When a write fails for any reason but a pending migration.
     */
    public function count(IntegrationKey $key, string $calledFrom): void
    {
        $address = IpAddress::parse($calledFrom)?->countedAs() ?? $calledFrom;
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $day = $now->format('Y-m-d');
        $at = $now->format(self::MOMENT_FORMAT);
        try {
            if ($this->addOne($key, $address, $day, $at)) {
                return;
            }
            $made = $this->store->statement(
                WorkingTable::KeyAddresses,
                'INSERT INTO key_addresses (integration_key_id, address, day, calls, first_at, last_at) VALUES (?, ?, ?, 1, ?, ?) '
                .'ON CONFLICT (integration_key_id, address, day) DO NOTHING',
                [$key->id, $address, $day, $at, $at],
            );
            if ($made === 0) {
                $this->addOne($key, $address, $day, $at);

                return;
            }
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return;
            }

            throw $exception;
        }
        $rows = $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id);
        $seenHereBefore = (clone $rows)->where('address', $address)->where('day', '<>', $day)->exists();
        $calledElsewhere = (clone $rows)->where('address', '<>', $address)->exists();
        if (! $seenHereBefore && $calledElsewhere) {
            $this->events->countRefusal(SecurityEventKind::KeyNewAddress, $key->public_id.' '.$address);
        }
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
     * when it has none), and its calls in the days of the history, the days before it, with how many of
     * those days had a call.
     *
     * @param  \DateTimeInterface  $day  A moment on the day.
     * @param  int  $historyDays  How many days before it to add up; at least one.
     * @return list<array{keyRowId: int, calls: int, firstDay: string, earlierCalls: int, earlierDays: int}> In the order the keys were made.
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
            ->where('day', '<=', $on)
            ->whereIn('integration_key_id', fn (Builder $called): Builder => $called->select('integration_key_id')->from(WorkingTable::KeyAddresses->value)->where('day', $on))
            ->groupBy('integration_key_id')->orderBy('integration_key_id')->get();
        $days = [];
        foreach ($rows as $row) {
            /** @var object{integration_key_id: int|string, calls: int|string, first_day: ?string, earlier_calls: int|string, earlier_days: int|string} $row */
            $days[] = [
                'keyRowId' => (int) $row->integration_key_id,
                'calls' => (int) $row->calls,
                'firstDay' => $row->first_day ?? $on,
                'earlierCalls' => (int) $row->earlier_calls,
                'earlierDays' => (int) $row->earlier_days,
            ];
        }

        return $days;
    }

    /**
     * Remove the rows of days more than some days before today (UTC), but for a key's newest row for
     * each address and its rows of the first day it called, which are kept for as long as the key is.
     * Running it again removes nothing more.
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
        $before = CarbonImmutable::instance($this->clock->now())->utc()->startOfDay()->subDays($keepDays)->format('Y-m-d');

        $table = WorkingTable::KeyAddresses->value;

        return $this->store->write(WorkingTable::KeyAddresses, static fn (Builder $rows): int => $rows->where('day', '<', $before)
            ->whereExists(static fn (Builder $later): Builder => $later->selectRaw('1')->from($table.' AS later')
                ->whereColumn('later.integration_key_id', $table.'.integration_key_id')->whereColumn('later.address', $table.'.address')->whereColumn('later.day', '>', $table.'.day'))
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
