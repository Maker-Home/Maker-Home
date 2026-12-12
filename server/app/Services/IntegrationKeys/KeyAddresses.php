<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\IntegrationKeys\KeyAddressSeen;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityEvents;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\IpAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Where each integration key calls from (docs/design.md SEC-28, API-22): the one place a key's addresses
 * and its calls are counted, in the working table `key_addresses`, and where a key calling from an
 * address it has not called from before raises a security event of its own type.
 *
 * An address is kept as a rate limit counts it (SEC-7): an IPv4 address as it is, an IPv6 one by its
 * /64, so a host that moves inside its own network is not new. Every address of a private network or of
 * the server's own host (10/8, 172.16/12, 192.168/16, fc00::/7 and loopback) is one address,
 * {@see PRIVATE_NETWORK}: a frontend beside the server on the same host reaches it from there, and a
 * container given another address on that network is the same caller, not a new one. Each call adds one
 * to its key's row for that address and that UTC day, which keeps the count of calls for each key and day
 * that the alert on a volume far from a key's norm reads. The first address a key ever calls from is
 * recorded and raises no event, and is answered as the key's first, once for each key, so that a key
 * that signs people in can say it went into use ({@see StoredKeyVerifier}). Whether a key called before
 * is read under a lock on the key, taken once its new row is written, so of two first calls at once from
 * two addresses the later sees the earlier and raises its event, and neither address is ever seen without
 * one, nor is either key's first answered twice. While the table's migration is pending nothing is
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

    /** What every address of a private network or of the server's own host is counted as. */
    public const string PRIVATE_NETWORK = 'privateNetwork';

    /**
     * @param  WorkingStore  $store  Writes and reads the rows.
     * @param  SecurityEvents  $events  Counts a call from a new address.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How many days an address is remembered.
     * @param  LoggerInterface  $log  Where a new address is written.
     * @param  ConnectionResolverInterface  $connections  The one transaction of a new address's row and its event. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Puts the new addresses of one key one after another.
     */
    public function __construct(
        private WorkingStore $store,
        private SecurityEvents $events,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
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
     * @return KeyAddressSeen Whether the address is the key's first, new for it (and its event was
     *                        raised), or known; known while the table's migration is pending.
     *
     * @throws QueryException When a write fails for any reason but a pending migration.
     */
    public function count(IntegrationKey $key, string $calledFrom): KeyAddressSeen
    {
        $address = self::countedAs($calledFrom);
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $day = $now->format('Y-m-d');
        $at = $now->format(self::MOMENT_FORMAT);
        $remembered = $now->startOfDay()->subDays(max(1, $this->settings->integer(IntegrationKeySettings::ADDRESS_KEEP_DAYS)))->format('Y-m-d');
        try {
            $seen = $this->connections->connection()->transaction(function () use ($key, $address, $day, $at, $remembered): KeyAddressSeen {
                if ($this->addOne($key, $address, $day, $at)) {
                    return KeyAddressSeen::Known;
                }
                $made = $this->store->statement(
                    WorkingTable::KeyAddresses,
                    'INSERT INTO key_addresses (integration_key_id, address, day, calls, first_at, last_at) VALUES (?, ?, ?, 1, ?, ?) '
                    .'ON CONFLICT (integration_key_id, address, day) DO NOTHING',
                    [$key->id, $address, $day, $at, $at],
                );
                if ($made === 0) {
                    $this->addOne($key, $address, $day, $at);

                    return KeyAddressSeen::Known;
                }
                // Another new address of the key, written in a transaction not yet committed, is not seen
                // here: held one after the other, the later reads the earlier's row once it commits.
                if (! $this->locks->acquireForTransaction('integrationKey.addresses.'.$key->id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                    $this->log->warning('A new address of an integration key was judged while another was still being judged', ['integrationKeyId' => $key->public_id, 'address' => $address]);
                }
                $rows = $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id);
                $seenHereLately = (clone $rows)->where('address', $address)->where('day', '<>', $day)->where('day', '>=', $remembered)->exists();
                $calledBefore = (clone $rows)->where(static fn (Builder $other): Builder => $other->where('address', '<>', $address)->orWhere('day', '<>', $day))->exists();
                if (! $calledBefore) {
                    return KeyAddressSeen::First;
                }
                if ($seenHereLately) {
                    return KeyAddressSeen::Known;
                }
                $this->events->countRefusal(SecurityEventType::KeyNewAddress, $key->public_id.' '.$address);

                return KeyAddressSeen::New;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return KeyAddressSeen::Known;
            }

            throw $exception;
        }
        if ($seen === KeyAddressSeen::New) {
            $this->log->warning('An integration key called from a new address', ['integrationKeyId' => $key->public_id, 'address' => $address]);
        }

        return $seen;
    }

    /**
     * What an address a key called from is counted as: {@see PRIVATE_NETWORK} for one of a private
     * network or of the server's own host, an IPv4 address as it is, an IPv6 one by its /64, and text
     * that is no address as it came.
     *
     * @param  string  $calledFrom  The address, as the API layer read the connection.
     */
    public static function countedAs(string $calledFrom): string
    {
        $address = IpAddress::parse($calledFrom);
        if ($address === null) {
            return $calledFrom;
        }
        $text = $address->text();
        if ($text === '::1' || str_starts_with($text, '127.') || filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
            return self::PRIVATE_NETWORK;
        }

        return $address->countedAs();
    }

    /**
     * Whether a key is established at an address, as against one new to it (docs/design.md SEC-63): it is
     * the first address the key ever called from, or one the key called from on an earlier UTC day within
     * the days an address is remembered. A frontend's own server is where its key is established; an
     * address the key reached first today, after calling from elsewhere, is not, and is where a stolen key
     * would be used, so it is new to the key until the day is over, as {@see count()} judges a new address
     * by the day. The address is counted as {@see count()} counts it ({@see countedAs()}), so every address
     * of a private network is one. While the table's migration is pending no address is established.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  string  $calledFrom  The address of the call, as the API layer read the connection.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function isEstablished(IntegrationKey $key, string $calledFrom): bool
    {
        $address = self::countedAs($calledFrom);
        $today = CarbonImmutable::instance($this->clock->now())->utc()->startOfDay();
        $remembered = $today->subDays(max(1, $this->settings->integer(IntegrationKeySettings::ADDRESS_KEEP_DAYS)))->format('Y-m-d');
        try {
            $rows = $this->store->table(WorkingTable::KeyAddresses)->where('integration_key_id', $key->id);
            if ((clone $rows)->where('address', $address)->where('day', '<', $today->format('Y-m-d'))->where('day', '>=', $remembered)->exists()) {
                return true;
            }

            return (clone $rows)->orderBy('first_at')->orderBy('day')->value('address') === $address;
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return false;
            }

            throw $exception;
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
