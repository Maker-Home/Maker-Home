<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\Permissions\HoldingType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Permissions\HoldingRef;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * When each holding was last used (docs/design.md PRM-8, D154): the stamp the permission function writes
 * when it answers yes because of a role or a certification, kept in the working table of the holding's
 * type, `role_grant_uses` for a role given and `certification_holding_uses` for a certification held, and
 * the one reader of it for the answers that carry `lastUsedAt`.
 *
 * A holding is stamped at most once an hour, and the stamp is written outside the transaction of the call
 * that used it: once that transaction commits, or at once where none is open, so a call holds no lock on a
 * holding while its transaction is open. A use asked inside the transaction (a record, a field) is stamped
 * only where the call went through: a call refused or failed there is rolled back and stamps nothing of it.
 * The operation's own permission is asked before the transaction opens and is stamped at once, since the
 * holding let the call in, whatever the call is answered after. The write reads the stamps first, without a lock, and writes only those an hour or more old, taking
 * their rows in order of row key, so a burst of calls of one person takes no lock after the first and two
 * calls that stamp the same holdings in opposite orders never wait on each other reversed. This process
 * does not ask again within the hour for a holding it stamped or found stamped. A stamp is a fact of use and
 * never a decision: nothing reads it to allow or refuse. While a table's migration is pending nothing is
 * stamped in it and nothing is read from it, so an answer is still given: a read or a write made inside a
 * transaction runs under a savepoint of its own, so a missing table leaves the transaction around it
 * usable, and once a table is found missing this process stops asking for it.
 *
 * A role given is stamped only while it has not ended. A certification held is stamped as the permission
 * function was just given it, counting, by the certifications part: whether it counts is that part's to
 * say, so the stamp reads none of its tables.
 */
final class HoldingUses
{
    /** How long a stamp stands before the holding is stamped again. */
    public const int EVERY_SECONDS = 3600;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** @var array<string, int> When this process last stamped a person's holding, as a Unix time, by `person:type:holding`. */
    private array $stamped = [];

    /** @var array<string, true> The tables this process found missing, by the holding type's value: their migration is pending. */
    private array $missing = [];

    /**
     * @param  WorkingStore  $store  Writes and reads the tables.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionResolverInterface  $connections  The savepoint a read or a carry inside a transaction runs under. Its default connection is asked at each call.
     * @param  AfterTransactions  $after  Writes a stamp once the transaction it was asked in commits.
     * @param  LoggerInterface  $log  Told of a stamp that could not be written after its call committed.
     */
    public function __construct(
        private readonly WorkingStore $store,
        private readonly ClockInterface $clock,
        private readonly ConnectionResolverInterface $connections,
        private readonly AfterTransactions $after,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Stamp the holdings through which a person's roles or certifications just allowed something, those of
     * them that count now: only those holdings, so a use under one limit never marks another holding. The
     * stamp is written once the transaction open now commits, or at once where none is open, and never where
     * it is rolled back ({@see write()}). A stamp that fails after the commit is logged as a warning and the
     * call stands: a note of use is never a reason to fail a call that has committed.
     *
     * @param  PublicId  $personId  The person.
     * @param  list<HoldingRef>  $refs  The holdings that allowed it.
     *
     * @throws QueryException When a write made at once, outside any transaction, fails for any reason but a
     *                        pending migration.
     */
    public function stamp(PublicId $personId, array $refs): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        if ($this->due($personId, $refs, $now) === []) {
            return;
        }
        if ($this->connections->connection()->transactionLevel() === 0) {
            $this->write($personId, $refs, $now);

            return;
        }
        $this->after->runOnceCommitted(function () use ($personId, $refs, $now): void {
            try {
                $this->write($personId, $refs, $now);
            } catch (QueryException $failure) {
                // The call has committed: a note of use never fails it, nor what waits for the commit behind it.
                $this->log->warning('When a role or certification was last used could not be written', [
                    'holdings' => count($refs),
                    'exception' => $failure,
                ]);
            }
        });
    }

    /**
     * Carry one role given's stamp onto another, the later of the two kept, and remove the first's: a merge
     * folds a holding into the kept person's holding of the same role.
     *
     * @param  int  $fromGrantKey  The holding that is removed.
     * @param  int  $toGrantKey  The holding that stays.
     *
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function carry(int $fromGrantKey, int $toGrantKey): void
    {
        if (isset($this->missing[HoldingType::RoleGrant->value])) {
            return;
        }
        $carry = function () use ($fromGrantKey, $toGrantKey): void {
            $this->store->statement(
                WorkingTable::RoleGrantUses,
                'INSERT INTO role_grant_uses (role_grant_id, last_used_at) SELECT ?, last_used_at FROM role_grant_uses WHERE role_grant_id = ? '
                .'ON CONFLICT (role_grant_id) DO UPDATE SET last_used_at = GREATEST(role_grant_uses.last_used_at, EXCLUDED.last_used_at)',
                [$toGrantKey, $fromGrantKey],
            );
            $this->store->statement(WorkingTable::RoleGrantUses, 'DELETE FROM role_grant_uses WHERE role_grant_id = ?', [$fromGrantKey]);
        };
        try {
            $this->outsideAbort($carry);
        } catch (QueryException $exception) {
            $this->noteMissing(HoldingType::RoleGrant, $exception);
        }
    }

    /**
     * When each of some holdings of one type was last used.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  list<int>  $keys  The holdings' row keys.
     * @return array<int, CarbonImmutable> By row key; a holding never used is left out, and so is every
     *                                     holding while its table's migration is pending.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function lastUsedAt(HoldingType $type, array $keys): array
    {
        if ($keys === [] || isset($this->missing[$type->value])) {
            return [];
        }
        try {
            return $this->outsideAbort(fn (): array => $this->lastUsedAtOf($type, $keys));
        } catch (QueryException $exception) {
            $this->noteMissing($type, $exception);

            return [];
        }
    }

    /**
     * Write the stamps of some holdings, each where it is due: read first, without a lock, and written only
     * where a stamp would move, in the order of the holdings' row keys, so a stamp under an hour old takes no
     * lock and two writes of several holdings never wait on each other reversed.
     *
     * @param  PublicId  $personId  The person.
     * @param  list<HoldingRef>  $refs  The holdings that allowed it.
     * @param  CarbonImmutable  $now  When they were used.
     *
     * @throws QueryException When a statement fails for any reason but a pending migration.
     */
    private function write(PublicId $personId, array $refs, CarbonImmutable $now): void
    {
        $moment = $now->format(self::MOMENT_FORMAT);
        $due = $this->due($personId, $refs, $now);
        foreach (HoldingType::cases() as $type) {
            $keys = $due[$type->value] ?? [];
            if ($keys === [] || isset($this->missing[$type->value])) {
                continue;
            }
            try {
                $keys = $this->unstamped($type, $keys, $now);
                if ($keys !== []) {
                    $this->outsideAbort(fn (): int => $this->upsert($type, $personId, array_values($keys), $moment));
                }
            } catch (QueryException $exception) {
                $this->noteMissing($type, $exception);

                continue;
            }
            foreach (array_keys($keys) as $key) {
                $this->stamped[$key] = $now->getTimestamp();
            }
        }
    }

    /**
     * The holdings of a person this process has not stamped within the hour, by type and then by
     * `person:type:holding`.
     *
     * @param  PublicId  $personId  The person.
     * @param  list<HoldingRef>  $refs  The holdings.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<string, array<string, int>> The row keys, by the type's value and then by `person:type:holding`.
     */
    private function due(PublicId $personId, array $refs, CarbonImmutable $now): array
    {
        $due = [];
        foreach ($refs as $ref) {
            $key = $personId->value.':'.$ref->id();
            $last = $this->stamped[$key] ?? null;
            if ($last === null || $last > $now->getTimestamp() || $now->getTimestamp() - $last >= self::EVERY_SECONDS) {
                $due[$ref->type->value][$key] = $ref->key;
            }
        }

        return $due;
    }

    /**
     * The holdings of one type whose stamp would move, read without a lock: those never stamped, and those
     * stamped an hour or more before now. Each of the others is remembered as stamped when its stamp says, so
     * this process does not read it again within that hour.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  array<string, int>  $keys  The row keys, by `person:type:holding`.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<string, int> The row keys to write, by `person:type:holding`.
     *
     * @throws QueryException When the read fails.
     */
    private function unstamped(HoldingType $type, array $keys, CarbonImmutable $now): array
    {
        $found = $this->outsideAbort(fn (): array => $this->lastUsedAtOf($type, array_values($keys)));
        $byKey = array_flip($keys);
        foreach ($found as $rowKey => $last) {
            $key = $byKey[$rowKey] ?? null;
            if ($key !== null && $last > $now->subSeconds(self::EVERY_SECONDS)) {
                $this->stamped[$key] = $last->getTimestamp();
                unset($keys[$key]);
            }
        }

        return $keys;
    }

    /**
     * Write the stamps of some holdings of one type, taking their rows in order of row key. A stamp is moved
     * only where it is an hour or more old, so one written by another process since the read stands; a role
     * given is stamped only where it is the person's and has not ended.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  PublicId  $personId  The person.
     * @param  list<int>  $keys  The row keys.
     * @param  string  $moment  When they were used, as the database is given it.
     * @return int How many rows were written.
     *
     * @throws QueryException When the write fails.
     */
    private function upsert(HoldingType $type, PublicId $personId, array $keys, string $moment): int
    {
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));

        return match ($type) {
            HoldingType::RoleGrant => $this->store->statement(
                WorkingTable::RoleGrantUses,
                'INSERT INTO role_grant_uses (role_grant_id, last_used_at) '
                .'SELECT role_grants.id, ?::timestamptz FROM role_grants JOIN people ON people.id = role_grants.person_id '
                ."WHERE people.public_id = ? AND role_grants.id IN ({$placeholders}) "
                .'AND (role_grants.ends_at IS NULL OR role_grants.ends_at > ?::timestamptz) '
                .'ORDER BY role_grants.id '
                .'ON CONFLICT (role_grant_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at '
                .'WHERE role_grant_uses.last_used_at <= EXCLUDED.last_used_at - make_interval(secs => ?)',
                [$moment, $personId->value, ...$keys, $moment, self::EVERY_SECONDS],
            ),
            HoldingType::CertificationHolding => $this->store->statement(
                WorkingTable::CertificationHoldingUses,
                'INSERT INTO certification_holding_uses (certification_holding_id, last_used_at) '
                .'SELECT held.id, ?::timestamptz FROM (VALUES '.implode(', ', array_fill(0, count($keys), '(?::bigint)')).') AS held (id) '
                .'ORDER BY held.id '
                .'ON CONFLICT (certification_holding_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at '
                .'WHERE certification_holding_uses.last_used_at <= EXCLUDED.last_used_at - make_interval(secs => ?)',
                [$moment, ...$keys, self::EVERY_SECONDS],
            ),
        };
    }

    /**
     * When each of some holdings of one type was last used, read without a lock.
     *
     * @param  HoldingType  $type  The holdings' type.
     * @param  list<int>  $keys  The holdings' row keys.
     * @return array<int, CarbonImmutable> By row key; a holding never used is left out.
     *
     * @throws QueryException When the read fails.
     */
    private function lastUsedAtOf(HoldingType $type, array $keys): array
    {
        [$table, $column] = match ($type) {
            HoldingType::RoleGrant => [WorkingTable::RoleGrantUses, 'role_grant_id'],
            HoldingType::CertificationHolding => [WorkingTable::CertificationHoldingUses, 'certification_holding_id'],
        };
        $found = [];
        foreach ($this->store->table($table)->whereIn($column, $keys)->get([$column, 'last_used_at']) as $row) {
            $found[(int) $row->{$column}] = CarbonImmutable::parse((string) $row->last_used_at)->utc();
        }

        return $found;
    }

    /**
     * Run a statement so that its failure leaves the transaction open now usable: under a savepoint of its
     * own inside a transaction, and as it is outside one.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $statement  The statement.
     * @return TResult What it gave.
     *
     * @throws QueryException When the statement fails.
     */
    private function outsideAbort(\Closure $statement): mixed
    {
        $connection = $this->connections->connection();

        return $connection->transactionLevel() > 0 ? $connection->transaction($statement) : $statement();
    }

    /**
     * Remember that a type's table is missing, or throw what is not that.
     *
     * @param  HoldingType  $type  The type whose table was written or read.
     * @param  QueryException  $exception  What the statement threw.
     *
     * @throws QueryException When it is not a missing table.
     */
    private function noteMissing(HoldingType $type, QueryException $exception): void
    {
        if ($exception->getCode() !== self::UNDEFINED_TABLE) {
            throw $exception;
        }
        $this->missing[$type->value] = true;
    }
}
