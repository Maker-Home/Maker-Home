<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationState;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\RoleGrant;
use App\ApiClient\RoleList;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\Roles\PowerWords;

/**
 * What a person can do as an admin, one line for each source of their powers, as the card "What they can
 * do" on their page draws it (docs/design.md PRM-3, PRM-8, CERT-2): each role they hold now, as their
 * record carries it, and each certification they hold that counts now and carries permissions, as the
 * record's include of their holdings answers it (`certificationHoldings`, whose `carries` the API gives a
 * caller who may see the person's roles). Each line names the source, says its powers in words, for each
 * area with something given its count, "Members 15 of 70", or All permissions, as the roles' list counts
 * them (PowerWords), and when it was last used. A certification that carries nothing is not listed.
 *
 * The roles' permissions come from the roles (listRoles), read only where the person holds one; a
 * certification's from its record (readCertification), read for each holding listed, which is few; the
 * grid the counts are of from the catalogue (listPermissions), read only where a source is listed. A
 * role's line names who gave it where the record answers the giver (`grantedBy`). A read that is refused
 * leaves a role's powers unsaid, and says a certification's by the short words of each permission its
 * holding carries (`carriedPermissions`).
 *
 * A page that reads several things at once asks for the roles and the certifications with its other
 * reads ({@see self::ask()}), since both need only the record, and draws the lines from those calls
 * ({@see self::drawn()}); the catalogue, which needs their answers, is read as the lines are drawn.
 */
final readonly class PersonPowers
{
    /** The roles read for their permissions: the largest page a list gives (SEC-48). */
    private const int ROLES_READ = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PermissionCatalogue  $catalogue  The grid the counts are of.
     */
    public function __construct(
        private ApiPool $pool,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * Ask, in the request's pool, for the roles where the person holds one, and for the record of each
     * certification they hold that counts now and carries permissions. It sends nothing.
     *
     * @param  list<RoleGrant>  $roles  The roles they hold now, as their record carries them.
     * @param  ?CertificationHoldingList  $holdings  Their certification holdings, as their record's include gave them; null where it gave none.
     */
    public function ask(array $roles, ?CertificationHoldingList $holdings): AskedPowers
    {
        $carrying = self::carrying($holdings);
        $certifications = [];
        foreach ($carrying as $holding) {
            $certifications[$holding->id] = $this->pool->readCertification($holding->certification->id);
        }

        return new AskedPowers($roles, $carrying, $roles === [] ? null : $this->pool->listRoles(limit: self::ROLES_READ), $certifications);
    }

    /**
     * The lines of the card, from what {@see self::ask()} asked; the catalogue is read here, where a
     * source is listed.
     *
     * @param  AskedPowers  $asked  What was asked.
     * @return list<array{title: string, given: ?RoleGrant, powers: string, lastUsedAt: ?\DateTimeImmutable}>
     */
    public function drawn(AskedPowers $asked): array
    {
        $roles = $asked->roles;
        $roleRecords = self::roles($asked->roleList?->answer());
        $holdings = $asked->holdings;
        $certifications = [];
        foreach ($asked->certifications as $holdingId => $call) {
            $read = $call->answer();
            $certifications[$holdingId] = $read instanceof Refusal ? null : $read;
        }
        $read = array_filter($roles, static fn (RoleGrant $given): bool => isset($roleRecords[$given->role->id])) !== [] || array_filter($certifications) !== [];
        $grid = $read ? $this->catalogue->grid() : null;
        $grid = $grid instanceof PermissionGrid ? $grid : null;

        $lines = [];
        foreach ($roles as $given) {
            $role = $roleRecords[$given->role->id] ?? null;
            $lines[] = [
                'title' => $given->grantedBy === null ? $given->role->name.' (role)' : $given->role->name.' (role, given by '.$given->grantedBy->name.')',
                'given' => $given,
                'powers' => $role === null || $grid === null ? '' : PowerWords::of($grid, $role->permissions),
                'lastUsedAt' => $given->lastUsedAt,
            ];
        }
        foreach ($holdings as $holding) {
            $certification = $certifications[$holding->id];
            $lines[] = [
                'title' => PowerWords::certificationSource($holding->certification->name, $holding->validUntil),
                'given' => null,
                'powers' => $certification === null || $grid === null
                    ? self::carriedPowers($holding)
                    : self::certificationPowers($certification, $grid),
                'lastUsedAt' => $holding->lastUsedAt,
            ];
        }

        return $lines;
    }

    /**
     * A certification's powers in words, with where they reach.
     *
     * @param  Certification  $certification  The certification.
     * @param  PermissionGrid  $grid  The grid the counts are of.
     */
    private static function certificationPowers(Certification $certification, PermissionGrid $grid): string
    {
        $powers = PowerWords::of($grid, $certification->permissions);

        return $powers === '' ? '' : $powers.', '.PowerWords::within($certification->permissionsWithin);
    }

    /**
     * A certification's powers in words where its record could not be read: each permission its holding
     * carries, in the holding's own short words (`carriedPermissions`); their count where it gave none.
     *
     * @param  CertificationHolding  $holding  The holding.
     */
    private static function carriedPowers(CertificationHolding $holding): string
    {
        $summaries = [];
        foreach ($holding->carriedPermissions ?? [] as $carried) {
            $summaries[$carried->permission] = $carried->summary;
        }

        return PowerWords::permissions($holding->carries ?? [], $summaries);
    }

    /**
     * The roles, by their ids, as listRoles answered them.
     *
     * @param  RoleList|Refusal|null  $list  The answer; null where no role was asked for.
     * @return array<string, Role> None where it was refused or not asked.
     */
    private static function roles(RoleList|Refusal|null $list): array
    {
        if (! $list instanceof RoleList) {
            return [];
        }
        $by = [];
        foreach ($list->items as $role) {
            $by[$role->id] = $role;
        }

        return $by;
    }

    /**
     * The holdings that count now and carry permissions.
     *
     * @param  ?CertificationHoldingList  $holdings  The person's holdings, as their record's include gave them; null for none given.
     * @return list<CertificationHolding>
     */
    private static function carrying(?CertificationHoldingList $holdings): array
    {
        $carrying = [];
        foreach ($holdings === null ? [] : $holdings->items as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if (($state === CertificationState::Current || $state === CertificationState::DueForRenewal) && ($holding->carries ?? []) !== []) {
                $carrying[] = $holding;
            }
        }

        return $carrying;
    }
}
