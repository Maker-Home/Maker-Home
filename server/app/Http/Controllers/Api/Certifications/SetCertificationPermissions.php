<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\SetCertificationPermissionsRequest;
use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\CertificationResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set what a certification carries (PRM-3, PRM-5, PRM-7, CERT-1): the permissions it holds, one by one,
 * and where they reach, sent whole.
 *
 * The set takes effect on the next request of everyone who holds the certification. A certification never
 * carries the global admin permission, and nobody raises what a certification they hold carries; lowering
 * is allowed. Every holder of the global admin permission is told. A deleted certification takes no set.
 */
final readonly class SetCertificationPermissions
{
    /**
     * @param  ActedByCaller  $actors  Who sets it: the caller's person, or an integration key.
     */
    public function __construct(
        private CertificationPermissions $permissions,
        private CertificationResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Set them.
     *
     * @return Certification|Refusal A refusal with code `globalAdminOnCertification` for the global admin
     *                               permission among its permissions, `limitNotAllowed` for a reach
     *                               the certification has no area or program for, `ownRoles` for a raise of
     *                               one the caller holds, `permissionMissing` for a caller who does not
     *                               hold the global admin permission when it is read again under the lock,
     *                               or `notFound` for one deleted.
     */
    public function __invoke(SetCertificationPermissionsRequest $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $set = $this->permissions->set($certificationId, $request->set(), $by);

        return $set instanceof Refusal ? $set : $this->resources->certification($set, $caller);
    }
}
