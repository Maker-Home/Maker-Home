<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A document made from a certification (docs/design.md CNT-7, PRM-5): how an area's steward writes a tool's
 * procedure without being given every document. It is made not in the menu and not signed, for the holders of
 * the certification unless another audience is chosen, with its first version by whoever makes it, and added
 * last to the certification's documents, in one transaction, so its certification's stewards write it from the
 * moment it is made.
 */
final readonly class CertificationDocuments
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction it is made in. Its default connection is asked at each call.
     * @param  DocumentRepository  $repository  Makes the document.
     * @param  AttachedDocuments  $attached  Adds it to the certification's documents.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private DocumentRepository $repository,
        private AttachedDocuments $attached,
    ) {}

    /**
     * The audience a document made from a certification has where none is chosen: the certification's holders.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function holdersOf(Certification $certification): PeopleSetChoice
    {
        return new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
    }

    /**
     * Make a document and add it last to a certification's documents.
     *
     * @param  Certification  $certification  The certification the path named.
     * @param  DocumentWriting  $writing  What it says.
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  ActedBy  $by  Who makes it: a person, an integration key, or the system.
     * @param  string  $description  What it is, as kept; empty for none.
     * @return Document|Refusal The document; `notFound` for a deleted certification; what {@see DocumentRepository::create()}
     *                          refuses of the audience; what {@see AttachedDocuments::addLast()} refuses of a
     *                          certification that carries as many as it may. Nothing is made where it refuses.
     */
    public function create(Certification $certification, DocumentWriting $writing, ?PeopleSetChoice $audience, ActedBy $by, string $description = ''): Document|Refusal
    {
        if ($certification->retired_at !== null) {
            return StandardRefusals::notFound();
        }

        return $this->connections->connection()->transaction(function () use ($certification, $writing, $audience, $by, $description): Document|Refusal {
            $document = $this->repository->create($writing, $audience, false, $by, $description);
            if ($document instanceof Refusal) {
                return $document;
            }

            return $this->attached->addLast($certification, $document) ?? $document;
        });
    }
}
