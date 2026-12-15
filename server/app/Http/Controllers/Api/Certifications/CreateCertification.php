<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Resources\Certifications\Certification;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\CertificationResources;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\Places\NamedPlaces;
use App\Services\Requirements\Requirements;
use App\Support\Api\Caller;
use App\Support\Certifications\CertificationDetails;
use App\Support\Refusal;

/**
 * Define a certification (docs/design.md CERT-1, CERT-6, CERT-7, CERT-15): its name, the area it belongs
 * to if wanted, its figures, its programs and what a person must have before
 * it is granted to them, and the documents it carries (CNT-7), judged as a change judges them. Any agreement in use may be required by whoever defines it. An admin presses Add
 * certification on the Certifications page. An area's steward defines certifications in their own area,
 * or an area inside it, alone: an area they may not reach is refused exactly as one that does not exist is refused them, and a
 * certification of no area is a system admin's to define. A repeat with the same idempotency key
 * is answered with the first answer and defines nothing.
 */
final readonly class CreateCertification
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  NamedPlaces  $places  The area the body names.
     * @param  CertificationReferences  $references  The programs the body names.
     * @param  CertificationResources  $resources  The answer.
     * @param  Requirements  $requirements  Checks the agreements it is to require.
     * @param  AttachedDocuments  $documents  Checks and writes the documents it is to carry.
     */
    public function __construct(
        private Certifications $certifications,
        private NamedPlaces $places,
        private CertificationReferences $references,
        private CertificationResources $resources,
        private Requirements $requirements,
        private AttachedDocuments $documents,
    ) {}

    /**
     * Define it.
     *
     * @param  CreateCertificationRequest  $request  What it is.
     * @return Certification|Refusal A refusal with code `unknownReference` for an area, a program or an
     *                               agreement it is to require not found, or `permissionMissing` for no area,
     *                               from a caller who may define certifications only in some areas; what
     *                               {@see AttachedDocuments::checked()} or {@see AttachedDocuments::setOnCertification()}
     *                               refuses of the documents it is to carry, which the operation's transaction takes back
     *                               with the certification.
     */
    public function __invoke(CreateCertificationRequest $request): Certification|Refusal
    {
        $area = $this->places->areaOrNone(Caller::of($request), Permission::CertificationsCertificationCreate, $request->areaId(), 'areaId');
        if ($area instanceof Refusal) {
            return $area;
        }
        $program = $this->references->programOrNone($request->programId(), 'programId');
        if ($program instanceof Refusal) {
            return $program;
        }
        $refresher = $this->references->programOrNone($request->refresherProgramId(), 'refresherProgramId');
        if ($refresher instanceof Refusal) {
            return $refresher;
        }
        $requirements = $this->requirements->checked($request->requirements());
        if ($requirements instanceof Refusal) {
            return $requirements;
        }

        $made = $this->certifications->create(new CertificationDetails(
            $request->name(),
            $request->description(),
            $area,
            $request->validityDays(),
            $request->renewalOpensDays(),
            $request->renewableDaysAfterExpiry(),
            $request->renewalMethods(),
            $program,
            $refresher,
            $request->removesFromProgramChannel(),
            $requirements,
        ));
        // The documents are judged as a change judges them, against the certification just made, which carries none.
        $ids = $request->documentIds();
        $documents = $ids === null ? null : $this->documents->checked(Caller::of($request), $ids, $made);
        if ($documents instanceof Refusal) {
            return $documents;
        }
        $carried = $documents === null ? null : $this->documents->setOnCertification($made, $documents);
        if ($carried !== null) {
            return $carried;
        }

        return $this->resources->certification($made, Caller::of($request));
    }
}
