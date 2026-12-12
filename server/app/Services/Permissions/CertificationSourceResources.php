<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\CertificationGrantSources;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GrantType;
use App\Http\Resources\Roles\PermissionCertification;
use App\Support\Api\Caller;
use App\Support\Permissions\CertificationGrantSource;

/**
 * The certifications that give a permission, as the answers that name a source write them beside the roles
 * (docs/design.md PRM-8, CERT-6, SEC-10): each with where it gives it, until when its holding counts and
 * when it was last used, for every row of a page at once, in a fixed number of statements however many. The
 * answers that carry them are seen by whoever sees the person's roles; the certification's name is told
 * only to a caller who may see the person's holding of it, as the certifications part shows a holding, and
 * is null to any other.
 */
final readonly class CertificationSourceResources
{
    /**
     * @param  CertificationGrantSources  $certifications  Until when each holding counts, and the holding to ask of.
     * @param  GrantUses  $uses  When each holding was last used.
     * @param  Authorizer  $permissions  Whether the caller may see a holding.
     */
    public function __construct(
        private CertificationGrantSources $certifications,
        private GrantUses $uses,
        private Authorizer $permissions,
    ) {}

    /**
     * The answers for the certifications of each of some rows.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, list<CertificationGrantSource>>  $rows  Each row's certifications.
     * @param  Caller  $caller  Who is answered.
     * @return array<TKey, list<PermissionCertification>> Each row's answers, in its order; a holding no longer there is left out.
     */
    public function of(array $rows, Caller $caller): array
    {
        $keys = [];
        foreach ($rows as $givens) {
            foreach ($givens as $given) {
                $keys[$given->holdingKey] = $given->holdingKey;
            }
        }
        $keys = array_values($keys);
        $counting = $this->certifications->getCountingHoldings($keys);
        $used = $this->uses->lastUsedAt(GrantType::CertificationHolding, $keys);
        $seen = [];
        $resources = [];
        foreach ($rows as $row => $givens) {
            $resources[$row] = [];
            foreach ($givens as $given) {
                $holding = $counting[$given->holdingKey] ?? null;
                if ($holding === null) {
                    continue;
                }
                $seen[$given->holdingKey] ??= $this->permissions->checkRecord($caller, [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView], $holding->holding) === true;
                $resources[$row][] = new PermissionCertification(
                    $given->certification->publicId(),
                    $seen[$given->holdingKey] ? $given->certification->name : null,
                    $given->within,
                    $holding->countsUntil,
                    $used[$given->holdingKey] ?? null,
                );
            }
        }

        return $resources;
    }
}
