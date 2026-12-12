<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Services\Certifications\CertificationStandings;
use App\Support\Permissions\CertificationSource;
use App\Support\Permissions\CountingHolding;
use App\Support\Permissions\NeededStanding;
use App\Support\Permissions\PermissionGrant;
use App\Support\Permissions\StoppedSource;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * The second source of permissions, as the certifications part answers it (docs/design.md PRM-1, PRM-3,
 * PRM-5, CERT-2, CERT-6): the holdings that count now of certifications in use that carry anything, each
 * with what it gives. Whether a holding counts, current or due for renewal, is the certifications part's
 * one condition, and what a certification gives is written once ({@see listGrants()}), so the permissions
 * part reads none of the certifications' tables and decides neither.
 *
 * Until the migration that lets a certification carry permissions has run, no certification gives
 * anything, and a server whose database is not yet upgraded keeps working.
 */
interface CertificationGrantSources
{
    /**
     * The person's holdings that count now, of certifications in use that carry anything, as a query of
     * two columns, `holding_key` and `certification_key`, for a caller to read in the same statement as
     * its own; null once the migration is known to be pending.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function getCountingHoldingsQuery(int $personKey): ?Builder;

    /**
     * Some holdings found by {@see getCountingHoldingsQuery()}, each with what it gives, in the order of their
     * row keys, in a fixed number of statements however many there are.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  array<int, int>  $holdings  The holding's row key to its certification's.
     * @return list<CertificationSource>
     */
    public function listSourcesForHoldings(int $personKey, array $holdings): array;

    /**
     * The person's holdings that count now, of certifications in use that carry anything, each with what
     * it gives.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<CertificationSource>
     */
    public function listSources(int $personKey): array;

    /**
     * Every holding that counts now of a certification in use that gives one permission, everywhere or
     * under a limit, ordered by the holder's row key and then the certification's, in a fixed number of
     * statements however many people hold it.
     *
     * @param  Permission  $permission  The permission.
     * @return list<CertificationSource>
     */
    public function listHolders(Permission $permission): array;

    /**
     * What one certification gives its holders: each permission it carries, everywhere or under each of
     * the limits its permissions reach; nothing where the record of its limit is gone or it is retired.
     *
     * @param  Certification  $certification  The certification.
     * @return list<PermissionGrant>
     */
    public function listGrants(Certification $certification): array;

    /**
     * Some holdings by their row keys, each with the last day it counts (CERT-6), for an answer that names
     * a certification as a source (PRM-8), in a fixed number of statements however many there are.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     * @return array<int, CountingHolding> By the holding's row key; one no longer there is left out.
     */
    public function getCountingHoldings(array $holdingKeys): array;

    /**
     * The person's holdings that no longer count, expired, lapsed or revoked (CERT-6, CERT-9), of
     * certifications in use that would give the permission were they counting, each with what it would
     * give of it, the one that stopped last first: what a refusal for the missing permission names. Read
     * only on that refusal, in a fixed number of statements however many there are.
     *
     * @param  int  $personKey  The person's row key.
     * @param  Permission  $permission  The permission refused.
     * @return list<StoppedSource>
     */
    public function listStoppedSources(int $personKey, Permission $permission): array;

    /**
     * The holdings that count on a day, current or due for renewal, of certifications not deleted, whatever
     * they carry, kept to the person and the certification two columns of the caller's own statement name:
     * a query to ask `EXISTS` or `NOT EXISTS` of, correlated to that statement, so a role's holding is kept
     * to those whose role's needed certifications all count (PRM-7) in the statement that reads it. It is
     * made of the one condition the doors read ({@see CertificationStandings::countingCondition()}).
     *
     * @param  string  $personColumn  The caller's column of the person's row key, qualified by its table.
     * @param  string  $certificationColumn  The caller's column of the certification's row key, qualified by its table.
     * @param  ?string  $day  The day asked about, `Y-m-d`; null for the organization's today.
     */
    public function getCountingHoldingCondition(string $personColumn, string $certificationColumn, ?string $day = null): Builder;

    /**
     * Where some people's holdings of some certifications stand today (PRM-7, PRM-8, CERT-8), in a fixed
     * number of statements however many: by the person's row key, then the certification's. A person who
     * holds a certification not at all is left out of it.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, array<int, NeededStanding>>
     */
    public function getNeededStandings(array $personKeys, array $certificationKeys): array;

    /**
     * Whether a statement that read {@see getCountingHoldingsQuery()} failed only because the migration is
     * pending; once it has, the query is no longer offered.
     *
     * @param  QueryException  $exception  What the statement threw.
     */
    public function isPendingMigration(QueryException $exception): bool;
}
