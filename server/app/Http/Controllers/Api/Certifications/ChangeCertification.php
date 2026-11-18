<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\Certifications;
use App\Services\Places\NamedPlaces;
use App\Support\Api\Caller;
use App\Support\Certifications\CertificationChange;
use App\Support\Refusal;

/**
 * Change a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12): any of its fields. An admin
 * presses Edit on a certification's page. A new area is asked for as well as the certification, so an
 * area's steward moves one only within their own area, and one given no area is a system admin's alone. A
 * new validity period takes effect today, so no holder's runs out at once. A deleted certification takes
 * no change.
 */
final readonly class ChangeCertification
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  NamedPlaces  $places  The area the body names.
     * @param  CertificationReferences  $references  The courses the body names.
     * @param  CertificationAnswers  $answers  The answer.
     */
    public function __construct(
        private Certifications $certifications,
        private NamedPlaces $places,
        private CertificationReferences $references,
        private CertificationAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCertificationRequest  $request  What changes.
     * @param  CertificationRecord  $certificationId  The certification the path named.
     * @return Certification|Refusal A refusal with code `unknownReference` for an area or a course not
     *                               found, `permissionMissing` for no area from a caller who may change
     *                               certifications only in some areas, `notFound` for one deleted, or
     *                               `malformed` naming `courseId` for a course that requires it.
     */
    public function __invoke(ChangeCertificationRequest $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $area = $request->sends('areaId') ? $this->places->areaOrNone(Caller::of($request), Permission::CertificationsCertificationManage, $request->text('areaId'), 'areaId') : null;
        if ($area instanceof Refusal) {
            return $area;
        }
        $course = $this->references->courseOrNone($request->text('courseId'), 'courseId');
        if ($course instanceof Refusal) {
            return $course;
        }
        $refresher = $this->references->courseOrNone($request->text('refresherCourseId'), 'refresherCourseId');
        if ($refresher instanceof Refusal) {
            return $refresher;
        }
        $changed = $this->certifications->change($certificationId, new CertificationChange(
            name: $request->text('name'),
            description: $request->text('description'),
            changesArea: $request->sends('areaId'),
            area: $area,
            changesValidity: $request->sends('validityDays'),
            validityDays: $request->number('validityDays'),
            renewalOpensDays: $request->number('renewalOpensDays'),
            renewableDaysAfterExpiry: $request->number('renewableDaysAfterExpiry'),
            renewalMethods: $request->renewalMethods(),
            changesCourse: $request->sends('courseId'),
            course: $course,
            changesRefresherCourse: $request->sends('refresherCourseId'),
            refresherCourse: $refresher,
            grantedByHand: $request->grantedByHand(),
            requiresIdCheck: $request->requiresIdCheck(),
        ));

        return $changed instanceof Refusal ? $changed : $this->answers->certification($changed, Caller::of($request));
    }
}
