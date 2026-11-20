<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\SetCertificationPermissionsRequest;
use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationPermissions;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set what a certification carries (docs/design.md PRM-3, PRM-5, PRM-7, CERT-1): a system admin presses
 * Save in the permissions of a certification's page, after its preview. Its level in each area, the
 * permissions apart and where they reach are sent whole, and take effect on the next request of everyone
 * who holds it. A certification never carries the global admin permission, and nobody raises what a
 * certification they hold carries; lowering is allowed. Every system admin is told. A deleted
 * certification takes no set.
 */
final readonly class SetCertificationPermissions
{
    /**
     * @param  CertificationPermissions  $permissions  What certifications carry.
     * @param  CertificationAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who sets it: the caller's person, or an integration key.
     */
    public function __construct(
        private CertificationPermissions $permissions,
        private CertificationAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Set them.
     *
     * @param  SetCertificationPermissionsRequest  $request  What it carries.
     * @param  CertificationRecord  $certificationId  The certification the path named.
     * @return Certification|Refusal A refusal with code `globalAdminOnCertification` for the global admin
     *                               permission among the permissions apart, `limitNotAllowed` for a reach
     *                               the certification has no area or course for, `ownRoles` for a raise of
     *                               one the caller holds, `permissionMissing` for a caller who no longer
     *                               holds the global admin permission, or `notFound` for one deleted.
     */
    public function __invoke(SetCertificationPermissionsRequest $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $set = $this->permissions->set($certificationId, $request->set(), $by);

        return $set instanceof Refusal ? $set : $this->answers->certification($set, $caller);
    }
}
