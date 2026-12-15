<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\CreateCertificationDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Certifications\Certification;
use App\Services\Documents\CertificationDocuments;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a document from a certification (docs/design.md CNT-7, PRM-5): an area's steward writes a tool's procedure
 * for a certification they manage, without being given every document. It is made not in the menu and not signed,
 * for the holders of the certification unless the caller chooses another audience, with its first version under
 * whoever made it, a person or an integration key, and added last to the certification's documents, twenty at
 * most. From then on the certification's stewards write it as well as the admins who manage documents. The
 * idempotency key is required, so a document sent twice is made once.
 */
final readonly class CreateCertificationDocument
{
    /**
     * @param  CertificationDocuments  $documents  Makes it and adds it to the certification.
     * @param  DocumentAuthors  $authors  Who is making it.
     * @param  DocumentResources  $resources  The answer.
     */
    public function __construct(
        private CertificationDocuments $documents,
        private DocumentAuthors $authors,
        private DocumentResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateCertificationDocumentRequest  $request  The document, and the request, which names the caller.
     * @param  Certification  $certificationId  The certification the path named.
     * @return DocumentResource|Refusal A refusal with code `unknownReference` for an audience that names nothing on
     *                                  record, or naming `certificationId` for a certification that carries twenty
     *                                  documents already; `notFound` for a deleted certification; or `unavailable`
     *                                  for a key while a version cannot keep it, or while the migration that lets a
     *                                  certification carry documents is pending.
     */
    public function __invoke(CreateCertificationDocumentRequest $request, Certification $certificationId): DocumentResource|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $audience = $request->sendsAudience() ? $request->audience() : CertificationDocuments::holdersOf($certificationId);
        $document = $this->documents->create($certificationId, $request->writing(), $audience, $by, $request->description());

        return $document instanceof Refusal ? $document : $this->resources->one(Caller::of($request), $document);
    }
}
