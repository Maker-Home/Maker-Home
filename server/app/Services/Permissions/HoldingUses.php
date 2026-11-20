<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\Permissions\HoldingType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Permissions\HoldingRef;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * When each holding was last used (docs/design.md PRM-8, D154): the stamp the permission function writes
 * when it answers yes because of a role or a certification, kept in the working table of the holding's
 * type, `role_grant_uses` for a role given and `certification_holding_uses` for a certification held, and
 * the one reader of it for the answers that carry `lastUsedAt`.
 *
 * A holding is stamped at most once an hour: the statement itself leaves a stamp less than an hour old as
 * it is, and this process does not ask again within the hour for a holding it stamped, so a burst of calls
 * writes once. A stamp is a fact of use and never a decision: nothing reads it to allow or refuse. While
 * a table's migration is pending nothing is stamped in it and nothing is read from it, so an answer is
 * still given: a stamp made inside a transaction runs under a savepoint of its own, so a missing table
 * leaves the transaction around it usable, and once a table is found missing this process stops asking
 * for it.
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
     * @param  ConnectionResolverInterface  $connections  The savepoint a stamp inside a transaction runs under. Its default connection is asked at each call.
     */
    public function __construct(
        private readonly WorkingStore $store,
        private readonly ClockInterface $clock,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    /**
     * Stamp the holdings through which a person's roles or certifications just allowed something, those of
     * them that count now: only those holdings, so a use under one limit never marks another holding.
     *
     * @param  PublicId  $personId  The person.
     * @param  list<HoldingRef>  $refs  The holdings that allowed it.
     *
     * @throws QueryException When a write fails for any reason but a pending migration.
     */
    public function stamp(PublicId $personId, array $refs): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $due = [];
        foreach ($refs as $ref) {
            $key = $personId->value.':'.$ref->id();
            $last = $this->stamped[$key] ?? null;
            if ($last === null || $last > $now->getTimestamp() || $now->getTimestamp() - $last >= self::EVERY_SECONDS) {
                $due[$ref->type->value][$key] = $ref->key;
            }
        }
        $moment = $now->format(self::MOMENT_FORMAT);
        foreach (HoldingType::cases() as $type) {
            $keys = $due[$type->value] ?? [];
            if ($keys === [] || isset($this->missing[$type->value])) {
                continue;
            }
            $placeholders = implode(', ', array_fill(0, count($keys), '?'));
            $write = match ($type) {
                HoldingType::RoleGrant => fn (): int => $this->store->statement(
                    WorkingTable::RoleGrantUses,
                    'INSERT INTO role_grant_uses (role_grant_id, last_used_at) '
                    .'SELECT role_grants.id, ?::timestamptz FROM role_grants JOIN people ON people.id = role_grants.person_id '
                    ."WHERE people.public_id = ? AND role_grants.id IN ({$placeholders}) "
                    .'AND (role_grants.ends_at IS NULL OR role_grants.ends_at > ?::timestamptz) '
                    .'ON CONFLICT (role_grant_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at '
                    .'WHERE role_grant_uses.last_used_at <= EXCLUDED.last_used_at - make_interval(secs => ?)',
                    [$moment, $personId->value, ...array_values($keys), $moment, self::EVERY_SECONDS],
                ),
                HoldingType::CertificationHolding => fn (): int => $this->store->statement(
                    WorkingTable::CertificationHoldingUses,
                    'INSERT INTO certification_holding_uses (certification_holding_id, last_used_at) '
                    .'SELECT held.id, ?::timestamptz FROM (VALUES '.implode(', ', array_fill(0, count($keys), '(?::bigint)')).') AS held (id) '
                    .'ON CONFLICT (certification_holding_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at '
                    .'WHERE certification_holding_uses.last_used_at <= EXCLUDED.last_used_at - make_interval(secs => ?)',
                    [$moment, ...array_values($keys), self::EVERY_SECONDS],
                ),
            };
            try {
                // Inside a transaction a failed statement would abort it, so the stamp has a savepoint.
                $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($write) : $write();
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
            $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($carry) : $carry();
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
        [$table, $column] = match ($type) {
            HoldingType::RoleGrant => [WorkingTable::RoleGrantUses, 'role_grant_id'],
            HoldingType::CertificationHolding => [WorkingTable::CertificationHoldingUses, 'certification_holding_id'],
        };
        $read = fn (): array => $this->store->table($table)->whereIn($column, $keys)->get([$column, 'last_used_at'])->all();
        try {
            $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            $this->noteMissing($type, $exception);

            return [];
        }
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->{$column}] = CarbonImmutable::parse((string) $row->last_used_at)->utc();
        }

        return $found;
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
