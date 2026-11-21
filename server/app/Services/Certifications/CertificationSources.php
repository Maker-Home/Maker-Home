<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\HeldCertificationSources;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\Courses\Course;
use App\Services\Memberships\MembershipDays;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\CertificationSource;
use App\Support\Permissions\CountingHolding;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\NeededStanding;
use App\Support\Permissions\PermissionGiving;
use App\Support\Permissions\StoppedSource;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;

/**
 * The certifications part's answer to what its holdings give (docs/design.md PRM-3, PRM-5, CERT-2,
 * CERT-6, CERT-9): a holding gives while it counts, current or due for renewal by the one condition the
 * doors read ({@see CertificationStandings::countingCondition()}), of a certification not deleted, so an
 * expired, lapsed or revoked holding gives nothing from the next call on, and a renewal gives again.
 *
 * What a certification gives is worked out here once ({@see givingsOf()}), from its levels and its
 * permissions apart ({@see LevelPermissions::givenBy()}) within its limit ({@see PermissionGiving::within()}):
 * everywhere; the area it is managed from, while that area is not retired; or each course not retired
 * whose instructor certification it is. The limit is derived and never stored (P6). One whose record is
 * gone gives nothing and is logged, and so is a stored limit the code no longer knows: it fails closed. A
 * permission apart the catalogue no longer holds gives nothing and is logged, as for a role, and a
 * certification never gives the global admin permission (PRM-3, PRM-7), so a stored one gives nothing
 * and is logged.
 *
 * Until the migration that lets a certification carry permissions has run, nothing is given: a read that
 * meets a missing column or table runs under a savepoint of its own inside a transaction, so the
 * transaction stays usable, and once one is found missing this process asks no more.
 */
final class CertificationSources implements HeldCertificationSources
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** PostgreSQL's code for a column that does not exist. */
    private const string UNDEFINED_COLUMN = '42703';

    /** The SQL condition of a certification that carries anything: a level above none in one of the eight areas, or a permission apart. */
    private const string CARRIES = "(certifications.members_level <> 'none' OR certifications.money_level <> 'none' OR certifications.events_level <> 'none' "
        ."OR certifications.certifications_level <> 'none' OR certifications.access_level <> 'none' OR certifications.messages_level <> 'none' "
        ."OR certifications.reports_level <> 'none' OR certifications.system_level <> 'none' "
        .'OR EXISTS (SELECT 1 FROM certification_permissions_apart apart WHERE apart.certification_id = certifications.id))';

    /** Whether this process found the migration pending. */
    private bool $missing = false;

    /**
     * @param  CertificationStandings  $standings  The condition of a holding that counts.
     * @param  MembershipDays  $days  The organization's today.
     * @param  ConnectionResolverInterface  $connections  The savepoint a read inside a transaction runs under. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  Where a limit or a permission that gives nothing is reported.
     */
    public function __construct(
        private readonly CertificationStandings $standings,
        private readonly MembershipDays $days,
        private readonly ConnectionResolverInterface $connections,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * The person's holdings that count now, of certifications in use that carry anything, as a query of
     * `holding_key` and `certification_key`.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function countingHoldingsOf(int $personKey): ?Builder
    {
        if ($this->missing) {
            return null;
        }

        return $this->counting()
            ->where('certification_holdings.person_id', $personKey)
            ->select(['certification_holdings.id as holding_key', 'certification_holdings.certification_id as certification_key']);
    }

    /**
     * Some holdings found by {@see countingHoldingsOf()}, each with what it gives.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  array<int, int>  $holdings  The holding's row key to its certification's.
     * @return list<CertificationSource>
     */
    #[\Override]
    public function sources(int $personKey, array $holdings): array
    {
        if ($holdings === [] || $this->missing) {
            return [];
        }
        $certifications = $this->read(static fn (): array => Certification::query()->whereIn('id', array_values(array_unique($holdings)))->get()->keyBy('id')->all()) ?? [];
        $givings = $this->givingsOf(array_values($certifications));
        ksort($holdings);
        $sources = [];
        foreach ($holdings as $holdingKey => $certificationKey) {
            $certification = $certifications[$certificationKey] ?? null;
            if ($certification instanceof Certification) {
                $sources[] = new CertificationSource($personKey, $holdingKey, $certification, $givings[$certificationKey] ?? []);
            }
        }

        return $sources;
    }

    /**
     * The person's holdings that count now, of certifications in use that carry anything, each with what
     * it gives.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<CertificationSource>
     */
    #[\Override]
    public function of(int $personKey): array
    {
        $query = $this->countingHoldingsOf($personKey);
        $rows = $query === null ? null : $this->read(static fn (): array => $query->get()->all());
        $holdings = [];
        foreach ($rows ?? [] as $row) {
            $holdings[(int) $row->holding_key] = (int) $row->certification_key;
        }

        return $this->sources($personKey, $holdings);
    }

    /**
     * Every holding that counts now of a certification in use that gives one permission.
     *
     * @param  Permission  $permission  The permission.
     * @return list<CertificationSource>
     */
    #[\Override]
    public function holdersOf(Permission $permission): array
    {
        if ($this->missing) {
            return [];
        }
        $carrying = $this->read(fn (): array => $this->mayGive(Certification::query()->whereNull('retired_at'), $permission)->orderBy('id')->get()->all());
        if ($carrying === null || $carrying === []) {
            return [];
        }
        $givings = $this->givingsOf(array_values($carrying));
        $giving = [];
        foreach ($carrying as $certification) {
            $of = array_values(array_filter($givings[$certification->id] ?? [], static fn (PermissionGiving $given): bool => $given->permission === $permission));
            if ($of !== []) {
                $giving[$certification->id] = [$certification, $of];
            }
        }
        if ($giving === []) {
            return [];
        }
        $rows = $this->read(fn (): array => $this->counting()
            ->whereIn('certification_holdings.certification_id', array_keys($giving))
            ->orderBy('certification_holdings.person_id')->orderBy('certification_holdings.certification_id')->orderBy('certification_holdings.id')
            ->get(['certification_holdings.id', 'certification_holdings.person_id', 'certification_holdings.certification_id'])->all()) ?? [];
        $sources = [];
        foreach ($rows as $row) {
            [$certification, $of] = $giving[(int) $row->certification_id];
            $sources[] = new CertificationSource((int) $row->person_id, (int) $row->id, $certification, $of);
        }

        return $sources;
    }

    /**
     * What one certification gives its holders.
     *
     * @param  Certification  $certification  The certification.
     * @return list<PermissionGiving>
     */
    #[\Override]
    public function givings(Certification $certification): array
    {
        if ($certification->retired_at !== null || $this->missing) {
            return [];
        }

        return $this->givingsOf([$certification])[$certification->id] ?? [];
    }

    /**
     * The permissions apart some certifications carry as stored, for their answer: one statement however
     * many, each in the catalogue's order, a key the catalogue no longer holds left out; none for any while
     * the migration is pending.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Permission>> By the certification's row key; one that carries none is left out.
     */
    public function apartOfEach(array $certificationKeys): array
    {
        if ($certificationKeys === [] || $this->missing) {
            return [];
        }
        $keys = array_values(array_unique($certificationKeys));
        $carried = [];
        foreach ($this->read(static fn (): array => CertificationPermissionApart::query()->whereIn('certification_id', $keys)->get(['certification_id', 'permission'])->all()) ?? [] as $row) {
            $permission = $row->catalogued();
            if ($permission !== null) {
                $carried[$row->certification_id][] = $permission;
            }
        }

        return array_map(static fn (array $apart): array => array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission, $apart, true))), $carried);
    }

    /**
     * What one certification would give its holders were it to carry other levels, permissions apart and
     * reach, by the same rule as {@see givings()}: for a preview of a set before it is saved. The global
     * admin permission, which a certification never gives, gives nothing here too.
     *
     * @param  Certification  $certification  The certification, as stored.
     * @param  AreaLevels  $levels  The levels it would carry.
     * @param  list<Permission>  $apart  The permissions apart it would carry.
     * @param  ?PermissionsWithin  $within  Where they would reach; null for everywhere.
     * @return list<PermissionGiving>
     */
    public function givingsIf(Certification $certification, AreaLevels $levels, array $apart, ?PermissionsWithin $within): array
    {
        if ($certification->retired_at !== null || $this->missing) {
            return [];
        }
        $carried = LevelPermissions::givenBy($levels, array_values(array_filter($apart, static fn (Permission $permission): bool => $permission !== Permission::SystemGlobalAdmin)));
        if ($carried === []) {
            return [];
        }
        $as = clone $certification;
        $as->permissions_within = $within?->value;
        $limits = $this->limitsOf([$as]);

        return PermissionGiving::within($carried, array_key_exists($as->id, $limits) ? $limits[$as->id] : []);
    }

    /**
     * Some holdings by their row keys, each with the last day it counts: three statements, however many.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     * @return array<int, CountingHolding> By the holding's row key.
     */
    #[\Override]
    public function countingUntil(array $holdingKeys): array
    {
        if ($holdingKeys === []) {
            return [];
        }
        $holdings = CertificationHolding::query()->with('certification')->whereIn('id', array_values(array_unique($holdingKeys)))->orderBy('id')->get()->all();
        $starts = $this->lastStarts($holdings);
        $today = $this->days->today();
        $counting = [];
        foreach ($holdings as $holding) {
            $start = $starts[$holding->id] ?? null;
            if ($start !== null) {
                $counting[$holding->id] = new CountingHolding($holding, $this->standings->standing($holding->certification, $start, $holding->revoked_at !== null, $today)->validUntil);
            }
        }

        return $counting;
    }

    /**
     * The person's holdings that no longer count, of certifications in use that would give the permission,
     * the one that stopped last first: one statement where there are none, and six at most.
     *
     * @param  int  $personKey  The person's row key.
     * @param  Permission  $permission  The permission refused.
     * @return list<StoppedSource>
     */
    #[\Override]
    public function stoppedGiving(int $personKey, Permission $permission): array
    {
        if ($this->missing) {
            return [];
        }
        [$condition, $bindings] = $this->standings->countingCondition($this->days->today());
        $holdings = $this->read(fn (): array => CertificationHolding::query()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $personKey)
            ->whereNull('certifications.retired_at')
            ->whereRaw("NOT {$condition}", $bindings)
            ->whereIn('certification_holdings.certification_id', $this->mayGive(Certification::query(), $permission)->select('id'))
            ->orderBy('certification_holdings.id')
            ->select('certification_holdings.*')
            ->get()->all()) ?? [];
        if ($holdings === []) {
            return [];
        }
        (new CertificationHolding)->newCollection($holdings)->load('certification');
        $certifications = [];
        foreach ($holdings as $holding) {
            $certifications[$holding->certification_id] = $holding->certification;
        }
        $givings = $this->givingsOf(array_values($certifications));
        $starts = $this->lastStarts($holdings);
        $today = $this->days->today();
        $stopped = [];
        foreach ($holdings as $holding) {
            $of = array_values(array_filter($givings[$holding->certification_id] ?? [], static fn (PermissionGiving $given): bool => $given->permission === $permission));
            $start = $starts[$holding->id] ?? null;
            if ($of === [] || $start === null) {
                continue;
            }
            $revoked = $holding->revoked_at !== null;
            $until = $this->standings->standing($holding->certification, $start, $revoked, $today)->validUntil;
            $at = $revoked ? $holding->revoked_at : ($until === null ? null : $this->days->startOf(self::dayAfter($until)));
            if ($at !== null) {
                $stopped[] = [$at->getTimestamp(), $holding->id, new StoppedSource($holding, $revoked, $of)];
            }
        }
        usort($stopped, static fn (array $one, array $other): int => [$other[0], $other[1]] <=> [$one[0], $one[1]]);

        return array_map(static fn (array $entry): StoppedSource => $entry[2], $stopped);
    }

    /**
     * What some certifications give, each written once, as {@see givings()} answers for one: three
     * statements at most, however many, and nothing for a retired one.
     *
     * @param  list<Certification>  $certifications  The certifications, with their levels read.
     * @return array<int, list<PermissionGiving>> By the certification's row key.
     */
    public function givingsOfEach(array $certifications): array
    {
        $inUse = array_values(array_filter($certifications, static fn (Certification $certification): bool => $certification->retired_at === null));
        if ($inUse === [] || $this->missing) {
            return [];
        }
        // A certification read before the migration has no levels: none gives anything yet.
        if (! array_key_exists(Certification::levelColumn(PermissionArea::Members), $inUse[0]->getAttributes())) {
            $this->missing = true;

            return [];
        }

        return $this->givingsOf($inUse);
    }

    /**
     * Whether a certification carries anything as stored, whatever it gives now: a level above none in some
     * area, or a permission apart, the global admin permission and a key the catalogue no longer holds
     * included, so a question of who may grant it fails closed. None while the migration is pending.
     *
     * @param  Certification  $certification  The certification, as read.
     */
    public function carriesAsStored(Certification $certification): bool
    {
        if ($this->missing || ! array_key_exists(Certification::levelColumn(PermissionArea::Members), $certification->getAttributes())) {
            return false;
        }
        foreach (PermissionArea::cases() as $area) {
            if ($certification->getAttribute(Certification::levelColumn($area)) !== Level::None->value) {
                return true;
            }
        }

        return $this->read(static fn (): bool => CertificationPermissionApart::query()->where('certification_id', $certification->id)->exists()) ?? false;
    }

    /**
     * The SQL condition of a certification that carries anything, for a query that reads `certifications`;
     * one that matches nothing while the migration is pending.
     *
     * @return literal-string
     */
    public function carriesCondition(): string
    {
        return $this->missing ? 'FALSE' : $this->carries();
    }

    /**
     * The holdings that count on a day, of certifications not deleted, whatever they carry, kept to the
     * person and the certification the caller's columns name: one correlated query, made of the doors'
     * condition.
     *
     * @param  string  $personColumn  The caller's column of the person's row key, qualified by its table.
     * @param  string  $certificationColumn  The caller's column of the certification's row key, qualified by its table.
     * @param  ?string  $day  The day asked about, `Y-m-d`; null for the organization's today.
     */
    #[\Override]
    public function countingHoldingOf(string $personColumn, string $certificationColumn, ?string $day = null): Builder
    {
        [$condition, $bindings] = $this->standings->countingCondition($day ?? $this->days->today());

        return CertificationHolding::query()->toBase()
            ->selectRaw('1')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certification_holdings.person_id', $personColumn)
            ->whereColumn('certification_holdings.certification_id', $certificationColumn)
            ->whereNull('certifications.retired_at')
            ->whereRaw($condition, $bindings);
    }

    /**
     * Where some people's holdings of some certifications stand today: three statements, however many. A
     * holding of a deleted certification counts not at all, and says no day it stopped.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, array<int, NeededStanding>>
     */
    #[\Override]
    public function neededStandings(array $personKeys, array $certificationKeys): array
    {
        if ($personKeys === [] || $certificationKeys === []) {
            return [];
        }
        $holdings = CertificationHolding::query()->with('certification')
            ->whereIn('person_id', array_values(array_unique($personKeys)))
            ->whereIn('certification_id', array_values(array_unique($certificationKeys)))
            ->orderBy('id')->get()->all();
        $starts = $this->lastStarts($holdings);
        $today = $this->days->today();
        $standings = [];
        foreach ($holdings as $holding) {
            $start = $starts[$holding->id] ?? null;
            if ($start === null) {
                continue;
            }
            $known = $standings[$holding->person_id][$holding->certification_id] ?? null;
            if ($known !== null && $known->counts) {
                continue;
            }
            $standings[$holding->person_id][$holding->certification_id] = $this->neededStanding($holding, $start, $today);
        }

        return $standings;
    }

    /**
     * Where one holding stands today, as a role that needs its certification reads it.
     *
     * @param  CertificationHolding  $holding  The holding, with its certification read.
     * @param  string  $start  The first day of its last grant's period, `Y-m-d`.
     * @param  string  $today  The organization's today, `Y-m-d`.
     */
    private function neededStanding(CertificationHolding $holding, string $start, string $today): NeededStanding
    {
        if ($holding->certification->retired_at !== null) {
            return new NeededStanding(false, null, null, null);
        }
        $revoked = $holding->revoked_at !== null;
        $standing = $this->standings->standing($holding->certification, $start, $revoked, $today);
        $after = $standing->validUntil === null ? null : self::dayAfter($standing->validUntil);

        return match ($standing->state) {
            CertificationState::Current => new NeededStanding(true, null, null, $standing->state),
            CertificationState::DueForRenewal => new NeededStanding(true, null, $after, $standing->state),
            CertificationState::Revoked => new NeededStanding(false, $holding->revoked_at === null ? null : $this->days->dayOf($holding->revoked_at), null, $standing->state),
            CertificationState::Expired, CertificationState::Lapsed => new NeededStanding(false, $after, null, $standing->state),
        };
    }

    /**
     * Whether a statement failed only because the migration is pending.
     *
     * @param  QueryException  $exception  What the statement threw.
     */
    #[\Override]
    public function isPendingMigration(QueryException $exception): bool
    {
        if (! in_array($exception->getCode(), [self::UNDEFINED_TABLE, self::UNDEFINED_COLUMN], true)) {
            return false;
        }
        $this->missing = true;

        return true;
    }

    /**
     * What some certifications give, each written once: the permissions their levels and their permissions
     * apart carry, within their limits. Three statements at most, however many certifications.
     *
     * @param  list<Certification>  $certifications  The certifications, with their levels read.
     * @return array<int, list<PermissionGiving>> By the certification's row key.
     */
    private function givingsOf(array $certifications): array
    {
        if ($certifications === []) {
            return [];
        }
        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $apart = [];
        foreach ($this->read(static fn (): array => CertificationPermissionApart::query()->whereIn('certification_id', $keys)->orderBy('id')->get()->all()) ?? [] as $row) {
            $permission = $row->catalogued();
            if ($permission === null || $permission === Permission::SystemGlobalAdmin) {
                $this->log->warning($permission === null ? 'A certification carries a permission the catalogue no longer holds' : 'A certification carries the global admin permission, which a certification never gives', ['certificationPermissionApartId' => $row->public_id, 'permission' => $row->permission]);

                continue;
            }
            $apart[$row->certification_id][] = $permission;
        }
        $limits = $this->limitsOf($certifications);
        $givings = [];
        foreach ($certifications as $certification) {
            $carried = LevelPermissions::givenBy($certification->levels(), $apart[$certification->id] ?? []);
            $givings[$certification->id] = $carried === [] ? [] : PermissionGiving::within($carried, array_key_exists($certification->id, $limits) ? $limits[$certification->id] : []);
        }

        return $givings;
    }

    /**
     * The limits each certification's permissions reach, worked out from the area it is managed from and
     * the courses whose instructor certification it is: null for everywhere, none where the record is
     * gone, which is logged. Two statements at most, read only where a certification needs them.
     *
     * @param  list<Certification>  $certifications  The certifications.
     * @return array<int, ?list<HoldingLimit>> By the certification's row key.
     */
    private function limitsOf(array $certifications): array
    {
        $byArea = array_values(array_filter($certifications, static fn (Certification $certification): bool => $certification->permissionsWithin() === PermissionsWithin::Area && $certification->area_id !== null));
        $areas = $byArea === [] ? [] : $this->read(static fn (): array => Area::query()->whereIn('id', array_map(static fn (Certification $certification): int => (int) $certification->area_id, $byArea))->whereNull('retired_at')->get(['id', 'public_id'])->keyBy('id')->all()) ?? [];
        $byCourse = array_values(array_filter($certifications, static fn (Certification $certification): bool => $certification->permissionsWithin() === PermissionsWithin::Course));
        $courses = [];
        foreach ($byCourse === [] ? [] : $this->read(static fn (): array => Course::query()->whereIn('instructor_certification_id', array_map(static fn (Certification $certification): int => $certification->id, $byCourse))->whereNull('retired_at')->orderBy('id')->get(['id', 'public_id', 'instructor_certification_id'])->all()) ?? [] as $course) {
            $courses[(int) $course->instructor_certification_id][] = new HoldingLimit(HoldingLimitType::Course, $course->public_id);
        }
        $limits = [];
        foreach ($certifications as $certification) {
            $within = $certification->permissionsWithin();
            $area = $certification->area_id === null ? null : ($areas[$certification->area_id] ?? null);
            $limits[$certification->id] = match (true) {
                $within === null => null,
                $within === PermissionsWithin::Area && $area !== null => [new HoldingLimit(HoldingLimitType::Area, $area->public_id)],
                $within === PermissionsWithin::Course && isset($courses[$certification->id]) => $courses[$certification->id],
                default => $this->gone($certification),
            };
        }

        return $limits;
    }

    /**
     * Keep a query of certifications to those that may give one permission: a level in its area that
     * includes it ({@see LevelPermissions::includedBy()}), or the permission carried apart. Whether each
     * gives it, and under which limits, is {@see givingsOf()}'s; this only spares reading the others.
     *
     * @param  EloquentBuilder<Certification>  $query  The query.
     * @param  Permission  $permission  The permission.
     * @return EloquentBuilder<Certification>
     */
    private function mayGive(EloquentBuilder $query, Permission $permission): EloquentBuilder
    {
        $area = $permission->area();
        $levels = array_values(array_map(static fn (Level $level): string => $level->value, array_filter(Level::cases(), static fn (Level $level): bool => in_array($permission, LevelPermissions::includedBy($area, $level), true))));

        return $query->where(static function (EloquentBuilder $either) use ($area, $levels, $permission): void {
            if ($levels !== []) {
                $either->whereIn(Certification::levelColumn($area), $levels);
            }
            $either->orWhereExists(static fn (Builder $apart): Builder => $apart->selectRaw('1')->from('certification_permissions_apart')
                ->whereColumn('certification_permissions_apart.certification_id', 'certifications.id')->where('certification_permissions_apart.permission', $permission->value));
        });
    }

    /**
     * The first day of each holding's last grant's period, by the holding's row key, in one statement.
     *
     * @param  array<CertificationHolding>  $holdings  The holdings.
     * @return array<int, string>
     */
    private function lastStarts(array $holdings): array
    {
        $keys = array_map(static fn (CertificationHolding $holding): int => $holding->id, $holdings);
        $starts = [];
        foreach (CertificationGrant::query()->whereIn('certification_holding_id', $keys)->whereRaw('id = (SELECT MAX(newest.id) FROM certification_grants newest WHERE newest.certification_holding_id = certification_grants.certification_holding_id)')->get(['certification_holding_id', 'period_starts_on']) as $grant) {
            $starts[$grant->certification_holding_id] = $grant->period_starts_on;
        }

        return $starts;
    }

    /**
     * The day after a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function dayAfter(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $day) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->modify('+1 day')->format('Y-m-d');
    }

    /**
     * Log a certification whose limit names no record in use, or a limit the code no longer knows: it
     * gives nothing.
     *
     * @param  Certification  $certification  The certification.
     * @return list<HoldingLimit> None.
     */
    private function gone(Certification $certification): array
    {
        $this->log->warning('A certification carries permissions within a limit whose record is gone, so it gives nothing', ['certificationId' => $certification->public_id, 'permissionsWithin' => $certification->permissions_within]);

        return [];
    }

    /**
     * The holdings that count today, current or due for renewal, of certifications not deleted that carry
     * anything, joined to their certification.
     */
    private function counting(): Builder
    {
        [$condition, $bindings] = $this->standings->countingCondition($this->days->today());

        return CertificationHolding::query()->toBase()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereNull('certifications.retired_at')
            ->whereRaw($condition, $bindings)
            ->whereRaw($this->carries());
    }

    /**
     * The SQL condition of a certification that carries anything, for a query that reads `certifications`:
     * a level above none in some area ({@see Certification::levels()}), or a permission apart.
     *
     * @return literal-string
     */
    private function carries(): string
    {
        return self::CARRIES;
    }

    /**
     * Run a read, or answer null where the migration is pending: inside a transaction under a savepoint of
     * its own, so a missing column or table leaves the transaction around it usable.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $read  The read.
     * @return ?TResult
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    private function read(\Closure $read): mixed
    {
        if ($this->missing) {
            return null;
        }
        try {
            return $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if (! $this->isPendingMigration($exception)) {
                throw $exception;
            }

            return null;
        }
    }
}
