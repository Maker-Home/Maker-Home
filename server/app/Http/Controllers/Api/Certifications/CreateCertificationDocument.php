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
 * Make a document from a certification (CNT-7, PRM-5): a document for the holders of a certification,
 * such as a tool's procedure, made by whoever manages the certification without the permission over every
 * document.
 *
 * It is made not in the menu and not signed, for the holders of the certification unless the caller chooses
 * another audience, with its first version under whoever made it, a person or an integration key, and
 * added last to the certification's documents, twenty at most. From then on whoever manages the
 * certification writes it, as the admins who manage documents do. The idempotency key is required, so a
 * document sent twice is made once.
 */
final readonly class CreateCertificationDocument
{
    /**
     * @param  DocumentAuthors  $authors  Who is making it: the caller's person, or an integration key.
     */
    public function __construct(
        private CertificationDocuments $documents,
        private DocumentAuthors $authors,
        private DocumentResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @return DocumentResource|Refusal A refusal with code `unknownReference` for an audience that names nothing on
     *                                  record, or naming `certificationId` for a certification that carries twenty
     *                                  documents already; `notFound` for a deleted certification; or `unavailable`
     *                                  for a key while a version cannot keep it, or while the database change that
     *                                  lets a certification carry documents is pending.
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
