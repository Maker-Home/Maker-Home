<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Http\Resources\Documents\DocumentAudience;
use App\Http\Resources\Documents\DocumentFile;
use App\Http\Resources\Documents\DocumentSigning;
use App\Http\Resources\Documents\DocumentVersion;
use App\Http\Resources\Documents\DocumentVersionFile;
use App\Http\Resources\Documents\DocumentVersionPdf;
use App\Http\Resources\Documents\DocumentYours;
use App\Http\Resources\Reference;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Models\Documents\DocumentVersionFile as DocumentVersionFileRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\PublicId;

/**
 * The answers of the documents tag (docs/design.md CNT-1, CNT-4, CNT-7, API-25), built in one place from the
 * records: the title and the body of the version a document stands at, who may read it and whether it is listed
 * from the document, whether it must be signed and on what terms, and what the document is to the caller. A document has one shape for every caller, its
 * read, a row of its list and every write to it.
 */
final readonly class DocumentResources
{
    /**
     * @param  DocumentRepository  $repository  The documents and their versions.
     * @param  DocumentFiles  $files  The documents' files.
     * @param  DocumentVersions  $versions  The files each version held, and who may read each document.
     * @param  IntegrationKeyService  $keys  The public ids of the keys that made versions.
     * @param  AttachedDocuments  $attached  The programs and certifications it goes with, and whose stewards write each.
     * @param  DocumentVersionPdfs  $pdfs  The PDF of each version given as one.
     * @param  PeopleSets  $sets  The names of the records the audiences name.
     * @param  ReadableDocuments  $readable  Whether the caller is in each document's audience.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentFiles $files,
        private DocumentVersions $versions,
        private IntegrationKeyService $keys,
        private AttachedDocuments $attached,
        private DocumentVersionPdfs $pdfs,
        private PeopleSets $sets,
        private ReadableDocuments $readable,
    ) {}

    /**
     * A document as its read gives it to the caller, with its body and its files, and the programs and
     * certifications it goes with, in two statements more, and the PDF of the version it stands at in one more
     * where that is given as one.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  ?DocumentVersionRecord  $current  The version it stands at, where the caller has it.
     */
    public function one(Caller $caller, Document $document, ?DocumentVersionRecord $current = null): DocumentResource
    {
        $current ??= $this->repository->current($document);
        $files = [];
        foreach ($this->files->of($document) as [$file, $stored]) {
            $files[] = DocumentFile::of($file, $stored);
        }
        $audience = $this->versions->audienceOf($document, $current);
        $inUse = $this->repository->readsEvery($caller) ? $this->repository->audienceInUse($audience) : null;
        $carriers = $this->attached->carriersOf($document);
        $inAudience = $this->readable->inAudience($caller, [$document], [$document->id => $current])[$document->id];

        return $this->getResource($document, $current, $audience, $this->sets->recordNames($audience === null ? [] : [$audience]), $inUse, $this->yours($caller, $document, $inAudience), $current->body, $files, [
            array_values(array_filter(array_map(Reference::ofAny(...), $carriers['programs']))),
            array_map(Reference::of(...), $carriers['certifications']),
        ], $this->pdfsOf([$current])[$current->id] ?? null);
    }

    /**
     * Documents in a list, as its rows give them to the caller, without their bodies or files. Whether each
     * audience can still be chosen is worked out only for a caller who reads every document, once for each
     * audience among them. Which acts the caller may take on a document hangs only on whether it must be signed and
     * whether it is retired, so the permission function is asked once for a document that must be signed and
     * once for one that need not; for a caller who does not manage documents, who may write some as a steward of
     * their certifications, it is asked of each document that need not be signed, and what those certifications are
     * is read for the page in one statement, only where the caller is a steward.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @return list<DocumentResource>
     */
    public function rows(Caller $caller, array $documents): array
    {
        $current = $this->repository->currentOf($documents);
        $everyDocument = $this->repository->readsEvery($caller);
        $inUse = [];
        $yours = [];
        // A steward writes some documents and not others: each is asked, and what their certifications are is read
        // for the whole page at once, the first time the permission function asks, which it does only of a steward.
        $oneByOne = ! $this->repository->changesAny($caller);
        if ($oneByOne) {
            $this->attached->readLaterTogether($documents);
        }
        $audiences = [];
        foreach ($documents as $document) {
            $audiences[$document->id] = $this->versions->audienceOf($document, $current[$document->id]);
        }
        // The records the audiences name are named for the whole page at once.
        $names = $this->sets->recordNames(array_values(array_filter($audiences)));
        // Whether the caller is in each audience is read for the whole page at once.
        $inAudience = $this->readable->inAudience($caller, $documents, $current);

        return array_map(function (Document $document) use ($caller, $current, $audiences, $names, $inAudience, $everyDocument, $oneByOne, &$inUse, &$yours): DocumentResource {
            $audience = $audiences[$document->id];
            $audienceInUse = $everyDocument ? ($inUse[self::keyOf($audience)] ??= $this->repository->audienceInUse($audience)) : null;
            $acts = $document->retired_at !== null ? new DocumentYours(false, false, false, false, false) : ($oneByOne && ! $document->mustBeSigned()
                ? $this->yours($caller, $document)
                : ($yours[$document->mustBeSigned() ? 'signed' : 'unsigned'] ??= $this->yours($caller, $document)));
            $acts = new DocumentYours($acts->mayChange, $acts->mayPublish, $acts->mayRetire, $acts->mayDeleteVersions, $inAudience[$document->id]);

            return $this->getResource($document, $current[$document->id], $audience, $names, $audienceInUse, $acts, null, null);
        }, $documents);
    }

    /**
     * Which acts the caller may take on a document, each asked of the permission function by its own pair: none
     * on a retired document.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  bool  $inAudience  Whether the caller is in its audience; a row's is set after, from the page's one reading.
     */
    private function yours(Caller $caller, Document $document, bool $inAudience = false): DocumentYours
    {
        return new DocumentYours(
            $this->repository->mayChange($caller, $document, ...DocumentRepository::CHANGE),
            $this->repository->mayChange($caller, $document, ...DocumentRepository::PUBLISH),
            $this->repository->mayChange($caller, $document, ...DocumentRepository::RETIRE),
            $this->repository->mayChange($caller, $document, ...DocumentRepository::DELETE_VERSION),
            $inAudience,
        );
    }

    /**
     * The answer for a document standing at a version.
     *
     * @param  Document  $document  The document.
     * @param  DocumentVersionRecord  $current  The version it stands at.
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  array<string, string>  $names  The names of the records audiences name, as {@see PeopleSets::recordNames()} answers them.
     * @param  ?bool  $audienceInUse  Whether the audience can still be chosen; null where it was not worked out.
     * @param  DocumentYours  $yours  Which acts the caller may take on the document.
     * @param  ?string  $body  Its body; null for a row.
     * @param  ?list<DocumentFile>  $files  Its files; null for a row.
     * @param  ?array{0: list<Reference>, 1: list<Reference>}  $carriers  The programs and the certifications it goes with; null for a row.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of the version it stands at, where that is given as one; null for text and for a row.
     */
    private function getResource(Document $document, DocumentVersionRecord $current, ?PeopleSetChoice $audience, array $names, ?bool $audienceInUse, DocumentYours $yours, ?string $body, ?array $files, ?array $carriers = null, ?DocumentVersionPdf $pdf = null): DocumentResource
    {
        $retired = $document->retired_at !== null;

        return new DocumentResource(
            $document->publicId(),
            $current->title,
            $document->description,
            $current->number,
            $current->created_at,
            DocumentAudience::of($audience, $names),
            ! $retired && $this->versions->inMenuOf($document),
            DocumentSigning::of($document),
            $document->retired_at,
            $yours,
            $audienceInUse,
            $current->link_url,
            $current->body_format,
            $body,
            $pdf,
            $files,
            $carriers[0] ?? null,
            $carriers[1] ?? null,
        );
    }

    /**
     * Versions of one document, each with the files it held and whether anyone signed it; and each given as a PDF
     * with its PDF, read for them all in one statement.
     *
     * @param  Document  $document  Their document.
     * @param  list<DocumentVersionRecord>  $versions  The versions.
     * @return list<DocumentVersion>
     */
    public function versions(Document $document, array $versions): array
    {
        $makers = array_values(array_unique(array_filter(array_map(static fn (DocumentVersionRecord $version): ?int => $version->made_by_person_id, $versions), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, string> $ids */
        $ids = $makers === [] ? [] : Person::query()->whereKey($makers)->pluck('public_id', 'id')->all();
        // A version read while the migration that keeps the key is pending has no such column, and names no key.
        $keyIds = $this->keys->referencesOf(array_map(static fn (DocumentVersionRecord $version): ?int => $version->made_by_integration_key_id, $versions));
        $held = $this->versions->filesOf($versions);
        $pdfs = $this->pdfsOf($versions);
        $signed = $this->repository->signedAmong($versions);
        $named = $this->repository->inPath($document);

        return array_map(static function (DocumentVersionRecord $version) use ($document, $ids, $keyIds, $held, $pdfs, $signed, $named): DocumentVersion {
            $maker = $version->made_by_person_id === null ? null : ($ids[$version->made_by_person_id] ?? null);
            $files = array_map(static fn (DocumentVersionFileRecord $file): DocumentVersionFile => DocumentVersionFile::of($file), $held[$version->id] ?? []);

            return new DocumentVersion(
                $document->publicId(),
                $version->number,
                $version->title,
                $version->body,
                $version->body_format,
                $version->link_url,
                $pdfs[$version->id] ?? null,
                $files,
                $maker === null ? null : self::publicId($maker),
                $version->made_by_integration_key_id === null ? null : ($keyIds[$version->made_by_integration_key_id] ?? null),
                $version->sign_again_by,
                $version->created_at,
                isset($signed[$version->id]),
                $named,
            );
        }, $versions);
    }

    /**
     * The PDF of each of some versions given as one, read for them all in one statement, and none for a version
     * of text.
     *
     * @param  list<DocumentVersionRecord>  $versions  The versions.
     * @return array<int, DocumentVersionPdf> By the row keys of those given as a PDF.
     *
     * @throws \LogicException When a version given as a PDF holds no file, which no version is written without.
     */
    private function pdfsOf(array $versions): array
    {
        $given = array_values(array_filter($versions, static fn (DocumentVersionRecord $version): bool => $version->body_format === DocumentBodyFormat::Pdf));
        $files = $given === [] ? [] : $this->pdfs->of($given);
        $resources = [];
        foreach ($given as $version) {
            $resources[$version->id] = DocumentVersionPdf::of($files[$version->id] ?? throw new \LogicException('A version given as a PDF holds its file.'));
        }

        return $resources;
    }

    /**
     * What tells one audience from another: the set's key and the record it names; empty for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  The audience; null for everyone.
     */
    private static function keyOf(?PeopleSetChoice $audience): string
    {
        return $audience === null ? '' : $audience->key->value.'/'.($audience->recordId ?? '');
    }

    /**
     * A stored public id as a value.
     *
     * @param  string  $text  The id as stored.
     *
     * @throws \LogicException When it is not one, which no id stored here is.
     */
    private static function publicId(string $text): PublicId
    {
        $id = PublicId::fromText($text);

        return $id instanceof PublicId ? $id : throw new \LogicException('A stored id is a public id.');
    }
}
