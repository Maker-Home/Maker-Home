<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationState;
use App\ApiClient\GivenRole;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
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
 * role's line names who gave it where the record answers the giver (`givenBy`). A read that is refused
 * leaves a role's powers unsaid, and says a certification's by the short words of each permission its
 * holding carries (`carriedPermissions`).
 */
final readonly class PersonPowers
{
    /** The roles read for their permissions: the largest page a list gives (SEC-48). */
    private const int ROLES_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The grid the counts are of.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The lines of the card.
     *
     * @param  list<GivenRole>  $roles  The roles they hold now, as their record carries them.
     * @param  ?CertificationHoldingList  $holdings  Their certification holdings, as their record's include gave them; null where it gave none.
     * @return list<array{title: string, given: ?GivenRole, powers: string, lastUsedAt: ?\DateTimeImmutable}>
     */
    public function of(array $roles, ?CertificationHoldingList $holdings): array
    {
        $roleRecords = $roles === [] ? [] : $this->roles();
        $holdings = self::carrying($holdings);
        $certifications = [];
        foreach ($holdings as $holding) {
            $read = $this->api->readCertification($holding->certification->id);
            $certifications[$holding->id] = $read instanceof Refusal ? null : $read;
        }
        $read = array_filter($roles, static fn (GivenRole $given): bool => isset($roleRecords[$given->role->id])) !== [] || array_filter($certifications) !== [];
        $grid = $read ? $this->catalogue->grid() : null;
        $grid = $grid instanceof PermissionGrid ? $grid : null;

        $lines = [];
        foreach ($roles as $given) {
            $role = $roleRecords[$given->role->id] ?? null;
            $lines[] = [
                'title' => $given->givenBy === null ? $given->role->name.' (role)' : $given->role->name.' (role, given by '.$given->givenBy->name.')',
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
     * The roles, by id, for their permissions; none where they cannot be read.
     *
     * @return array<string, Role>
     */
    private function roles(): array
    {
        $list = $this->api->listRoles(limit: self::ROLES_READ);
        if ($list instanceof Refusal) {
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
