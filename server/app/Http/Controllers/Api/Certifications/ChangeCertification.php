<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\CertificationResources;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Places\NamedPlaces;
use App\Services\Requirements\Requirements;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationChange;
use App\Support\Refusal;

/**
 * Change a certification (CERT-1, CERT-6, CERT-7, CERT-12): any of its fields, each taken as sent.
 *
 * A new area is asked for as well as the certification, so a caller limited to some areas moves one only
 * within their own, and one given no area is a holder of the permission for every record alone. A new
 * validity period takes effect today, so no holder's runs out at once. A deleted certification takes no
 * change. Of one that carries permissions, only a holder of the global admin permission changes how long it
 * lasts or how it is earned: its validity, its renewal, the programs that grant and refresh it, and its area
 * (PRM-7). Every change asks a recent reauthentication, since one can lengthen what it gives. The documents
 * it carries, where sent, replace the whole; a caller limited to some areas names only those it carries
 * already and those they write (CNT-7). Its requirements, where sent, replace the whole, and any agreement in
 * use may be named (CERT-15).
 */
final readonly class ChangeCertification
{
    /**
     * @param  ActedByCaller  $actors  Who is changing it: the caller's person, or an integration key.
     */
    public function __construct(
        private Certifications $certifications,
        private NamedPlaces $places,
        private CertificationReferences $references,
        private CertificationResources $resources,
        private ActedByCaller $actors,
        private AttachedDocuments $documents,
        private Requirements $requirements,
    ) {}

    /**
     * Change it.
     *
     * @return Certification|Refusal A refusal with code `unknownReference` for an area or a program not
     *                               found, `permissionMissing` for no area from a caller who may change
     *                               certifications only in some areas, or for a change of how long one
     *                               that carries permissions lasts or how it is earned from a caller who
     *                               does not hold the global admin permission, `notFound` for one deleted,
     *                               `limitNotAllowed` for no area on one whose permissions reach its area,
     *                               or `invalidArgument` naming `programId` for a program that requires it; what
     *                               {@see AttachedDocuments::checked()} refuses of the documents it is to carry,
     *                               and what {@see Requirements::checked()} refuses of what it is to require.
     */
    public function __invoke(ChangeCertificationRequest $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $area = $request->sends('areaId') ? $this->places->areaOrNone(Caller::of($request), Permission::CertificationsCertificationEdit, $request->text('areaId'), 'areaId') : null;
        if ($area instanceof Refusal) {
            return $area;
        }
        $program = $this->references->programOrNone($request->text('programId'), 'programId');
        if ($program instanceof Refusal) {
            return $program;
        }
        $refresher = $this->references->programOrNone($request->text('refresherProgramId'), 'refresherProgramId');
        if ($refresher instanceof Refusal) {
            return $refresher;
        }
        $ids = $request->documentIds();
        $documents = $ids === null ? null : $this->documents->checked(Caller::of($request), $ids, $certificationId);
        if ($documents instanceof Refusal) {
            return $documents;
        }
        $sentRequirements = $request->requirements();
        $requirements = $sentRequirements === null ? null : $this->requirements->checked($sentRequirements);
        if ($requirements instanceof Refusal) {
            return $requirements;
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
            changesProgram: $request->sends('programId'),
            program: $program,
            changesRefresherProgram: $request->sends('refresherProgramId'),
            refresherProgram: $refresher,
            documents: $documents,
            requirements: $requirements,
        ), $by);

        return $changed instanceof Refusal ? $changed : $this->resources->certification($changed, Caller::of($request));
    }
}
