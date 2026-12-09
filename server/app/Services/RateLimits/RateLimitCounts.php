<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\PostgresConnection;
use Psr\Clock\ClockInterface;

/**
 * The counts of the rate limits as the cache store keeps them (docs/design.md SEC-7): each count under the
 * key, the value and the expiry Laravel's limiter gives it, with the moment its window ends beside it under
 * the key's `:timer`, so Laravel's own reads of a count (`tooManyAttempts()`, `attempts()`,
 * `availableIn()`, `clear()`) answer the same.
 *
 * Where the store is the database on PostgreSQL, a count is counted, and checked against its number, in
 * one statement: an `INSERT ... ON CONFLICT DO UPDATE` that makes the count at one, or adds one to it in
 * the row's own lock, and answers the count it left
 * (https://www.postgresql.org/docs/current/sql-insert.html#SQL-ON-CONFLICT). A count past its window's end
 * counts as none, as Laravel's store reads it, and starts again at one with a new window. Two calls at the
 * number at once wait on the one row, so one is counted and the other refused. Laravel's limiter counts the
 * same with five statements, two of them in a transaction of its own. On any other store the limiter's own
 * steps count.
 */
final readonly class RateLimitCounts
{
    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts on any store but the database.
     * @param  CacheFactory  $caches  The cache stores.
     * @param  Config  $config  Names the store the limiter counts in.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RateLimiter $limiter,
        private CacheFactory $caches,
        private Config $config,
        private ClockInterface $clock,
    ) {}

    /**
     * Count one call under a key where the count is below its number, in one statement on the database:
     * the count it reached, or null where it was at the number already and nothing was counted.
     *
     * @param  string  $key  The count's key, as Laravel's limiter takes it.
     * @param  int  $maximum  The most calls the window allows.
     * @param  int  $window  The window, in seconds, of a count made now.
     */
    public function countUnder(string $key, int $maximum, int $window): ?int
    {
        $table = $this->table();
        if ($table === null) {
            return $this->limiter->tooManyAttempts($key, $maximum) ? null : $this->limiter->hit($key, $window);
        }

        return $this->upsert($table, $key, $window, $maximum);
    }

    /**
     * Count one call under a key whatever its number, in one statement on the database: the count it
     * reached.
     *
     * @param  string  $key  The count's key, as Laravel's limiter takes it.
     * @param  int  $window  The window, in seconds, of a count made now.
     *
     * @throws \LogicException When the store answers a count that is not a whole number.
     */
    public function count(string $key, int $window): int
    {
        $table = $this->table();
        if ($table === null) {
            return $this->limiter->hit($key, $window);
        }

        return $this->upsert($table, $key, $window, null) ?? throw new \LogicException('A count with no number is always counted.');
    }

    /**
     * Take back one from a count, in one step of the store, which moves no window's end. A take back that
     * finds nothing left is undone, so the count never goes below nothing.
     *
     * @param  string  $key  The count's key in the store.
     */
    public function takeBack(string $key): void
    {
        $table = $this->table();
        if ($table !== null) {
            // One statement of the table: the count less one, never below nothing.
            $table[0]->update(
                'update '.$table[1].' set "value" = \'i:\' || greatest('.self::storedCount($table[1]).' - 1, 0) || \';\' where "key" = ?',
                [$table[2].$key],
            );

            return;
        }
        $store = $this->store();
        $left = $store->decrement($key);
        if (is_int($left) && $left < 0) {
            $store->increment($key);
        }
    }

    /**
     * The cache store the limits are counted in.
     */
    public function store(): CacheRepository
    {
        $store = $this->config->get('cache.limiter');

        return $this->caches->store(is_string($store) ? $store : null);
    }

    /**
     * Where the limiter's store is the database on PostgreSQL, what a count is written with in one
     * statement: the connection, the table's name as SQL writes it, and the prefix of every key; null for
     * any other store, whose own steps count.
     *
     * @return ?array{0: PostgresConnection, 1: string, 2: string}
     */
    public function table(): ?array
    {
        $database = $this->store()->getStore();
        if (! $database instanceof DatabaseStore) {
            return null;
        }
        $connection = $database->getConnection();
        if (! $connection instanceof PostgresConnection) {
            return null;
        }
        $name = $this->config->get('cache.limiter');
        $table = $this->config->get('cache.stores.'.(is_string($name) ? $name : $this->config->get('cache.default')).'.table');

        return [$connection, $connection->getQueryGrammar()->wrapTable(is_string($table) ? $table : 'cache'), $database->getPrefix()];
    }

    /**
     * A count as the database store keeps it, read in SQL: PHP's serialized whole number, `i:<count>;`,
     * the form the store's own reads take back.
     *
     * @param  string  $table  The table's name as SQL writes it.
     */
    public static function storedCount(string $table): string
    {
        return 'substring('.$table.'."value" from 3 for length('.$table.'."value") - 3)::bigint';
    }

    /**
     * Count one under a key in one statement: the window's end made beside a count made or started again,
     * and the count made at one, started again at one past its window's end, or one more where it is below
     * the number or there is no number.
     *
     * @param  array{0: PostgresConnection, 1: string, 2: string}  $table  The table, as {@see table()} answers.
     * @param  string  $key  The count's key, as Laravel's limiter takes it.
     * @param  int  $window  The window, in seconds, of a count made now.
     * @param  ?int  $maximum  The most calls the window allows; null to count whatever the number.
     * @return ?int The count reached; null where it was at the number and nothing was counted.
     *
     * @throws \LogicException When the store answers a count that is not a whole number.
     */
    private function upsert(array $table, string $key, int $window, ?int $maximum): ?int
    {
        [$connection, $name, $prefix] = $table;
        $key = $prefix.$this->limiter->cleanRateLimiterKey($key);
        $now = $this->clock->now()->getTimestamp();
        $ends = $now + $window;
        $count = self::storedCount($name);
        $counted = $connection->selectOne(
            'with "timer" as (insert into '.$name.' ("key", "value", "expiration") values (?, ?, ?) on conflict ("key") do update set'
            .' "value" = excluded."value", "expiration" = excluded."expiration" where '.$name.'."expiration" <= ?)'
            .' insert into '.$name.' ("key", "value", "expiration") values (?, ?, ?) on conflict ("key") do update set'
            .' "value" = case when '.$name.'."expiration" <= ? then excluded."value" else \'i:\' || ('.$count.' + 1) || \';\' end,'
            .' "expiration" = case when '.$name.'."expiration" <= ? then excluded."expiration" else '.$name.'."expiration" end'
            .($maximum === null ? '' : ' where '.$name.'."expiration" <= ? or '.$count.' < ?')
            .' returning "value"',
            [$key.':timer', serialize($ends), $ends, $now, $key, serialize(1), $ends, $now, $now, ...($maximum === null ? [] : [$now, $maximum])],
            false,
        );
        if ($counted === null) {
            return null;
        }
        $value = is_object($counted) && isset($counted->value) && is_string($counted->value) ? unserialize($counted->value, ['allowed_classes' => false]) : null;

        return is_int($value) ? $value : throw new \LogicException('The limiter\'s store answered a count that is not a whole number.');
    }
}
