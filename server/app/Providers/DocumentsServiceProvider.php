<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Documents\DocumentLocks;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Documents\DocumentInclude;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Services\Audit\AuditRecordNames;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\AttachedDocumentsTables;
use App\Services\Documents\CertificationDocuments;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentFileNamePathResolver;
use App\Services\Documents\DocumentFileNameResource;
use App\Services\Documents\DocumentFilePathResolver;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentInMenuColumn;
use App\Services\Documents\DocumentPathResolver;
use App\Services\Documents\DocumentRecordResource;
use App\Services\Documents\DocumentReferenceHolder;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Services\Documents\DocumentRowLocks;
use App\Services\Documents\DocumentSearchSource;
use App\Services\Documents\DocumentSigningColumns;
use App\Services\Documents\DocumentVersionFilePathResolver;
use App\Services\Documents\DocumentVersionPathResolver;
use App\Services\Documents\DocumentVersionPdfs;
use App\Services\Documents\DocumentVersions;
use App\Services\Documents\DocumentVersionsInclude;
use App\Services\Documents\ReadableDocuments;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Documents\DocumentFileName;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use Illuminate\Support\ServiceProvider;

/**
 * The documents part (docs/design.md CNT-1 to CNT-6): documents for everyone or for a set of people, their
 * numbered versions, and the files attached to them.
 *
 * It declares the purpose a document's files are kept for, so the files part keeps them for their document and
 * refuses to delete a document that holds one, and the purpose of the PDF a version of an agreement given as one
 * holds; resolves the path parameters `documentId`, `documentFileId` and
 * `documentVersionNumber`, which name its records, and `documentFileName`, the name a file is put at, declaring
 * the two that are not ids; registers the answers of `documentId` and `documentFileName` for the check of a
 * write's `If-Match`; and registers its holder of references to people for a merge. Whether a document
 * keeps its own audience yet is asked of the database once for the life of the process, until it does.
 */
final class DocumentsServiceProvider extends ServiceProvider
{
    /**
     * Bind the questions of whether a document keeps its own audience yet, whether it keeps whether it must be
     * signed and whether programs and certifications carry documents yet, so each is asked once, and the lock
     * every change to a document takes.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(DocumentInMenuColumn::class);
        $this->app->singleton(DocumentSigningColumns::class);
        $this->app->singleton(AttachedDocumentsTables::class);
        $this->app->singleton(DocumentLocks::class, DocumentRowLocks::class);
        $this->app->singleton(AttachedDocumentResources::class);
        $this->app->singleton(AttachedDocuments::class);
        $this->app->singleton(CertificationDocuments::class);
        $this->app->singleton(DocumentResources::class);
        $this->app->singleton(DocumentAuthors::class);
        $this->app->singleton(DocumentRepository::class);
        $this->app->singleton(DocumentFileNameResource::class);
        $this->app->singleton(DocumentFileNamePathResolver::class);
        $this->app->singleton(DocumentFilePathResolver::class);
        $this->app->singleton(DocumentFiles::class);
        $this->app->singleton(DocumentPathResolver::class);
        $this->app->singleton(DocumentRecordResource::class);
        $this->app->singleton(DocumentReferenceHolder::class);
        $this->app->singleton(DocumentRowLocks::class);
        $this->app->singleton(DocumentSearchSource::class);
        $this->app->singleton(DocumentVersionFilePathResolver::class);
        $this->app->singleton(DocumentVersionPathResolver::class);
        $this->app->singleton(DocumentVersionPdfs::class);
        $this->app->singleton(DocumentVersions::class);
        $this->app->singleton(DocumentVersionsInclude::class);
        $this->app->singleton(ReadableDocuments::class);
    }

    /**
     * Declare the file purpose, the path parameters, the document's answer a write's If-Match is compared with,
     * and the holder.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A version is named by its title and its number, and its files through it.
        $recordNames->addNamedBy(DocumentVersion::class, AuditRecordNames::each(static fn (DocumentVersion $version): string => $version->title.', version '.$version->number));
        $recordNames->addThroughParent(DocumentVersionFile::class);
        $this->app->make(AuditRecordNames::class)->add(DocumentFile::class);
        // A document is named by the title of the version it stands at.
        $this->app->make(AuditRecordNames::class)->addNamedBy(Document::class, function (array $documents): array {
            /** @var list<Document> $documents */
            $current = $this->app->make(DocumentVersions::class)->currentOf($documents);

            return array_combine(array_map(static fn (Document $document): string => $document->public_id, $documents), array_map(static fn (Document $document): string => $current[$document->id]->title, $documents));
        });
        $this->app->make(RecordIncludes::class)->add(DocumentInclude::Versions, fn (): RecordInclude => $this->app->make(DocumentVersionsInclude::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Documents, fn (): SearchSource => $this->app->make(DocumentSearchSource::class));

        $this->app->make(FilePurposes::class)->declare(DocumentFiles::purpose());
        $this->app->make(FilePurposes::class)->declare(DocumentVersionPdfs::purpose());

        $paths = $this->app->make(PathRecords::class);
        $paths->register('documentId', fn (): PathRecordResolver => $this->app->make(DocumentPathResolver::class));
        $paths->registerResource(DocumentRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(DocumentRecordResource::class));
        $paths->register('documentFileId', fn (): PathRecordResolver => $this->app->make(DocumentFilePathResolver::class));
        $paths->register('documentVersionNumber', fn (): PathRecordResolver => $this->app->make(DocumentVersionPathResolver::class));
        $paths->register('documentFileName', fn (): PathRecordResolver => $this->app->make(DocumentFileNamePathResolver::class));
        $paths->registerResource(DocumentFileNameResource::PARAMETER, fn (): PathRecordResource => $this->app->make(DocumentFileNameResource::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('documentVersionNumber', 'The number of a version of the document, from 1.', pattern: DocumentVersionPathResolver::NUMBER_PATTERN);
        $schemas->declare('documentFileName', 'The name the file is put at on the document: letters, digits, dots, hyphens and underscores, beginning with a letter or a digit.', pattern: DocumentFileName::PATTERN, maxLength: DocumentFileName::MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DocumentReferenceHolder::class));
    }
}
