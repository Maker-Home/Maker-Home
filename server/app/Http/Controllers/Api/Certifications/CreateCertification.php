<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Resources\Certifications\Certification;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\Certifications;
use App\Services\Places\NamedPlaces;
use App\Services\Requirements\Requirements;
use App\Support\Api\Caller;
use App\Support\Certifications\CertificationFacts;
use App\Support\Refusal;

/**
 * Define a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15): its name, the area it is managed
 * from if wanted, its figures, its courses, whether it may be granted by hand and what a person must have before
 * it is granted to them. Any agreement in use may be required by whoever defines it. An admin presses Add
 * certification on the Certifications page. An area's steward defines certifications in their own area,
 * or an area inside it, alone: an area they may not reach is answered as one that does not exist, and a
 * certification managed from no area is a system admin's to define. A repeat with the same idempotency key
 * is answered with the first answer and defines nothing.
 */
final readonly class CreateCertification
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  NamedPlaces  $places  The area the body names.
     * @param  CertificationReferences  $references  The courses the body names.
     * @param  CertificationAnswers  $answers  The answer.
     * @param  Requirements  $requirements  Checks the agreements it is to require.
     */
    public function __construct(
        private Certifications $certifications,
        private NamedPlaces $places,
        private CertificationReferences $references,
        private CertificationAnswers $answers,
        private Requirements $requirements,
    ) {}

    /**
     * Define it.
     *
     * @param  CreateCertificationRequest  $request  What it is.
     * @return Certification|Refusal A refusal with code `unknownReference` for an area, a course or an
     *                               agreement it is to require not found, or `permissionMissing` for no area,
     *                               from a caller who may define certifications only in some areas.
     */
    public function __invoke(CreateCertificationRequest $request): Certification|Refusal
    {
        $area = $this->places->areaOrNone(Caller::of($request), Permission::CertificationsCertificationManage, $request->areaId(), 'areaId');
        if ($area instanceof Refusal) {
            return $area;
        }
        $course = $this->references->courseOrNone($request->courseId(), 'courseId');
        if ($course instanceof Refusal) {
            return $course;
        }
        $refresher = $this->references->courseOrNone($request->refresherCourseId(), 'refresherCourseId');
        if ($refresher instanceof Refusal) {
            return $refresher;
        }
        $requirements = $this->requirements->checked($request->requirements());
        if ($requirements instanceof Refusal) {
            return $requirements;
        }

        return $this->answers->certification($this->certifications->create(new CertificationFacts(
            $request->name(),
            $request->description(),
            $area,
            $request->validityDays(),
            $request->renewalOpensDays(),
            $request->renewableDaysAfterExpiry(),
            $request->renewalMethods(),
            $course,
            $refresher,
            $request->grantedByHand(),
            $request->requiresIdCheck(),
            $request->removesFromCourseChannel(),
            $requirements,
        )), Caller::of($request));
    }
}
