<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\PreviewCertificationPermissionsRequest;
use App\Http\Resources\Certifications\CertificationPermissionsPreview;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationPermissions;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Ask what setting a certification's permissions would do (docs/design.md PRM-3, PRM-7): a system admin's
 * page calls it as the permissions are edited, before Save, to show how many hold the certification now
 * and what each of them would gain and lose. Nothing is written. It refuses as the save would.
 */
final readonly class PreviewCertificationPermissions
{
    /**
     * @param  CertificationPermissions  $permissions  What certifications carry.
     * @param  ActedByCaller  $actors  Who would set it: the caller's person, or an integration key.
     */
    public function __construct(
        private CertificationPermissions $permissions,
        private ActedByCaller $actors,
    ) {}

    /**
     * The preview.
     *
     * @param  PreviewCertificationPermissionsRequest  $request  What it would carry.
     * @param  CertificationRecord  $certificationId  The certification the path named.
     * @return CertificationPermissionsPreview|Refusal A refusal with code `globalAdminOnCertification`,
     *                                                 `limitNotAllowed` or `ownRoles`, as the save would
     *                                                 give it, or `notFound` for one deleted.
     */
    public function __invoke(PreviewCertificationPermissionsRequest $request, CertificationRecord $certificationId): CertificationPermissionsPreview|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $preview = $this->permissions->preview($certificationId, $request->set(), $by);

        return $preview instanceof Refusal ? $preview : CertificationPermissionsPreview::of($preview);
    }
}
