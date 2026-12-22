<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * Announces a role given and a holding ended (PRM-7, D127, docs/design.md section 6.3): `role.granted`
 * and `role.ended`, each naming the person, the role, the holding, and whether the role carries the
 * global admin permission, so making someone a system admin can be told to the board. A change announces
 * in its own transaction, through the one announcer.
 *
 * A holding that reaches its end date is announced by the part's daily job ({@see announceReachedEnds()}),
 * which only announces: what the person may do follows from the end whether or not it has run. Each end
 * is announced once: its claim is a row of the working table `role_end_announcements`, written in the
 * transaction that announces it, so an end made by a change and found again by the job, or found by two
 * runs, is announced the first time only. A run reads every holding that has reached its end and has no
 * claim, however long ago it ended, so no end is lost to days the job did not run: the claims, and not a
 * window of recent days, are what keeps an end from being announced twice.
 */
final readonly class RoleAnnouncements
{
    /** How many holdings a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database and in a hook. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each announcement the job makes. Its default connection is asked at each call.
     * @param  WorkingStore  $store  Writes the claims.
     * @param  HookAnnouncer  $hooks  Announces.
     * @param  RoleGrantReader  $grants  What a role gives.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private RoleGrantReader $grants,
        private ClockInterface $clock,
    ) {}

    /**
     * Announce a role given, inside the transaction that gave it.
     *
     * @param  RoleGrant  $grant  The new holding.
     */
    public function granted(RoleGrant $grant): void
    {
        $this->hooks->announce(HookName::RoleGranted, [...$this->about($grant), 'endsAt' => $grant->ends_at?->utc()->format(self::MOMENT_FORMAT)]);
    }

    /**
     * Announce a holding ended, inside the transaction that ended it, unless its end was announced already.
     *
     * @param  RoleGrant  $grant  The holding, its end set.
     * @return bool Whether it was announced now.
     *
     * @throws \LogicException When the holding has no end.
     */
    public function ended(RoleGrant $grant): bool
    {
        if ($grant->ends_at === null) {
            throw new \LogicException('A holding with no end has not ended.');
        }
        $claimed = $this->store->write(WorkingTable::RoleEndAnnouncements, static fn (Builder $table): int => $table->insertOrIgnore([
            'role_grant_id' => $grant->id,
        ]));
        if ($claimed !== 1) {
            return false;
        }
        $this->hooks->announce(HookName::RoleEnded, [...$this->about($grant), 'endedAt' => $grant->ends_at->utc()->format(self::MOMENT_FORMAT)]);

        return true;
    }

    /**
     * Announce every holding that has reached its end and is not announced yet, each in a transaction of
     * its own.
     *
     * @return int How many were announced now.
     */
    public function announceReachedEnds(): int
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $announced = 0;
        RoleGrant::query()
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now->format(Role::MOMENT_FORMAT))
            ->whereNotIn('id', $this->store->table(WorkingTable::RoleEndAnnouncements)->select('role_grant_id'))
            ->chunkById(self::CHUNK, function (Collection $chunk) use (&$announced): void {
                foreach ($chunk as $grant) {
                    if ($this->connections->connection()->transaction(fn (): bool => $this->ended($grant))) {
                        $announced++;
                    }
                }
            });

        return $announced;
    }

    /**
     * What both hooks name.
     *
     * @param  RoleGrant  $grant  The holding.
     * @return array<string, string|bool>
     *
     * @throws \LogicException When the holding names a person or a role that is not there, which the
     *                         foreign keys forbid.
     */
    private function about(RoleGrant $grant): array
    {
        $person = Person::query()->whereKey($grant->person_id)->first();
        $role = Role::query()->whereKey($grant->role_id)->first();
        if ($person === null || $role === null) {
            throw new \LogicException('A holding names its person and its role.');
        }

        return [
            'personId' => $person->public_id,
            'roleId' => $role->public_id,
            'roleGrantId' => $grant->public_id,
            'carriesGlobalAdmin' => in_array(Permission::SystemGlobalAdmin, $this->grants->listGrantedPermissions($role), true),
        ];
    }
}
