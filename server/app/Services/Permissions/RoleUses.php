<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * When each given role was last used (docs/design.md PRM-8, D154): the stamp the permission function
 * writes when it answers yes because of a role, kept in the working table `role_grant_uses`, and the one
 * reader of it for the answers that carry `lastUsedAt`.
 *
 * A holding is stamped at most once an hour: the statement itself leaves a stamp less than an hour old as
 * it is, and this process does not ask again within the hour for a holding it stamped, so a burst of calls
 * writes once. A stamp is a fact of use and never a decision: nothing reads it to allow or refuse. While
 * the table's migration is pending nothing is stamped and nothing is read, so an answer is still given:
 * a stamp made inside a transaction runs under a savepoint of its own, so a missing table leaves the
 * transaction around it usable, and once the table is found missing this process stops asking for it.
 */
final class RoleUses
{
    /** How long a stamp stands before the holding is stamped again. */
    public const int EVERY_SECONDS = 3600;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** @var array<string, int> When this process last stamped a person's holding, as a Unix time, by `person:holding`. */
    private array $stamped = [];

    /** Whether this process found the table missing: its migration is pending. */
    private bool $missing = false;

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionInterface  $database  The savepoint a stamp inside a transaction runs under.
     */
    public function __construct(
        private readonly WorkingStore $store,
        private readonly ClockInterface $clock,
        private readonly ConnectionInterface $database,
    ) {}

    /**
     * Stamp the holdings through which a person's roles just allowed something, those of them that count
     * now: only those holdings, so a use under one limit never marks another holding of the same role.
     *
     * @param  PublicId  $personId  The person.
     * @param  list<int>  $grantKeys  The row keys of the holdings that allowed it.
     *
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function stamp(PublicId $personId, array $grantKeys): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $due = [];
        foreach ($grantKeys as $grantKey) {
            $key = $personId->value.':'.$grantKey;
            $last = $this->stamped[$key] ?? null;
            if ($last === null || $last > $now->getTimestamp() || $now->getTimestamp() - $last >= self::EVERY_SECONDS) {
                $due[$key] = $grantKey;
            }
        }
        if ($due === [] || $this->missing) {
            return;
        }
        $moment = $now->format(self::MOMENT_FORMAT);
        $placeholders = implode(', ', array_fill(0, count($due), '?'));
        $write = fn (): int => $this->store->statement(
            WorkingTable::RoleGrantUses,
            'INSERT INTO role_grant_uses (role_grant_id, last_used_at) '
            .'SELECT role_grants.id, ?::timestamptz FROM role_grants JOIN people ON people.id = role_grants.person_id '
            ."WHERE people.public_id = ? AND role_grants.id IN ({$placeholders}) "
            .'AND (role_grants.ends_at IS NULL OR role_grants.ends_at > ?::timestamptz) '
            .'ON CONFLICT (role_grant_id) DO UPDATE SET last_used_at = EXCLUDED.last_used_at '
            .'WHERE role_grant_uses.last_used_at <= EXCLUDED.last_used_at - make_interval(secs => ?)',
            [$moment, $personId->value, ...array_values($due), $moment, self::EVERY_SECONDS],
        );
        try {
            // Inside a transaction a failed statement would abort it, so the stamp has a savepoint.
            $this->database->transactionLevel() > 0 ? $this->database->transaction($write) : $write();
        } catch (QueryException $exception) {
            $this->noteMissing($exception);

            return;
        }
        foreach (array_keys($due) as $key) {
            $this->stamped[$key] = $now->getTimestamp();
        }
    }

    /**
     * Carry one holding's stamp onto another, the later of the two kept, and remove the first's: a merge
     * folds a holding into the kept person's holding of the same role.
     *
     * @param  int  $fromGrantKey  The holding that is removed.
     * @param  int  $toGrantKey  The holding that stays.
     *
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function carry(int $fromGrantKey, int $toGrantKey): void
    {
        if ($this->missing) {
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
            $this->database->transactionLevel() > 0 ? $this->database->transaction($carry) : $carry();
        } catch (QueryException $exception) {
            $this->noteMissing($exception);
        }
    }

    /**
     * When each of some holdings was last used.
     *
     * @param  list<int>  $grantKeys  The holdings' row keys.
     * @return array<int, CarbonImmutable> By row key; a holding never used is left out, and so is every
     *                                     holding while the table's migration is pending.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function lastUsedAt(array $grantKeys): array
    {
        if ($grantKeys === [] || $this->missing) {
            return [];
        }
        $read = fn (): array => $this->store->table(WorkingTable::RoleGrantUses)->whereIn('role_grant_id', $grantKeys)->get(['role_grant_id', 'last_used_at'])->all();
        try {
            $rows = $this->database->transactionLevel() > 0 ? $this->database->transaction($read) : $read();
        } catch (QueryException $exception) {
            $this->noteMissing($exception);

            return [];
        }
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->role_grant_id] = CarbonImmutable::parse((string) $row->last_used_at)->utc();
        }

        return $found;
    }

    /**
     * Remember that the table is missing, or throw what is not that.
     *
     * @param  QueryException  $exception  What the statement threw.
     *
     * @throws QueryException When it is not a missing table.
     */
    private function noteMissing(QueryException $exception): void
    {
        if ($exception->getCode() !== self::UNDEFINED_TABLE) {
            throw $exception;
        }
        $this->missing = true;
    }
}
