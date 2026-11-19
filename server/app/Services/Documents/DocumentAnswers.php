<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Http\Resources\Documents\DocumentAudience;
use App\Http\Resources\Documents\DocumentContent;
use App\Http\Resources\Documents\DocumentFile;
use App\Http\Resources\Documents\DocumentHeading;
use App\Http\Resources\Documents\DocumentVersion;
use App\Http\Resources\Documents\DocumentVersionFile;
use App\Http\Resources\Documents\ManagedDocumentHeading;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Models\Documents\DocumentVersionFile as DocumentVersionFileRecord;
use App\Models\People\Person;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PublicId;

/**
 * The answers of the documents tag (docs/design.md CNT-1, CNT-4, CNT-7), built in one place from the records:
 * the title and the body of the version a document stands at, and who may read it and whether it is listed
 * from the document.
 */
final readonly class DocumentAnswers
{
    /**
     * @param  DocumentBook  $book  The documents and their versions.
     * @param  DocumentFiles  $files  The documents' files.
     * @param  DocumentVersions  $versions  The files each version held, and who may read each document.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentFiles $files,
        private DocumentVersions $versions,
    ) {}

    /**
     * A document as it stands, with its files.
     *
     * @param  Document  $document  The document.
     * @param  ?DocumentVersionRecord  $current  The version it stands at, where the caller has it.
     */
    public function content(Document $document, ?DocumentVersionRecord $current = null): DocumentContent
    {
        $current ??= $this->book->current($document);
        $files = [];
        foreach ($this->files->of($document) as [$file, $stored]) {
            $files[] = DocumentFile::of($file, $stored);
        }

        return new DocumentContent($document->publicId(), $current->title, $current->body, DocumentAudience::of($this->versions->audienceOf($document, $current)), $this->versions->inMenuOf($document), $current->number, $current->created_at, $document->retired_at, $files);
    }

    /**
     * Documents in a list.
     *
     * @param  list<Document>  $documents  The documents.
     * @return list<DocumentHeading>
     */
    public function headings(array $documents): array
    {
        $current = $this->book->currentOf($documents);

        return array_map(fn (Document $document): DocumentHeading => new DocumentHeading(
            $document->publicId(),
            $current[$document->id]->title,
            DocumentAudience::of($this->versions->audienceOf($document, $current[$document->id])),
            $this->versions->inMenuOf($document),
            $current[$document->id]->number,
            $current[$document->id]->created_at,
            $document->retired_at,
        ), $documents);
    }

    /**
     * Documents in the list of every document, each saying whether its audience can still be chosen, which is
     * asked once for each audience among them.
     *
     * @param  list<Document>  $documents  The documents.
     * @return list<ManagedDocumentHeading>
     */
    public function managedHeadings(array $documents): array
    {
        $current = $this->book->currentOf($documents);
        $audiences = [];
        $inUse = [];
        foreach ($documents as $document) {
            $audience = $this->versions->audienceOf($document, $current[$document->id]);
            $audiences[$document->id] = $audience;
            $inUse[self::keyOf($audience)] ??= $this->book->audienceInUse($audience);
        }

        return array_map(fn (Document $document): ManagedDocumentHeading => new ManagedDocumentHeading(
            $document->publicId(),
            $current[$document->id]->title,
            DocumentAudience::of($audiences[$document->id]),
            $inUse[self::keyOf($audiences[$document->id])],
            $this->versions->inMenuOf($document),
            $current[$document->id]->number,
            $current[$document->id]->created_at,
            $document->retired_at,
        ), $documents);
    }

    /**
     * Versions of one document, each with the files it held: a file's bytes are kept only where the document as
     * it stands holds the same bytes under the same id.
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
        $held = $this->versions->filesOf($versions);
        $kept = [];
        foreach ($this->files->of($document) as [$file, $stored]) {
            $kept[$file->public_id] = $stored->public_id;
        }

        return array_map(static function (DocumentVersionRecord $version) use ($document, $ids, $held, $kept): DocumentVersion {
            $maker = $version->made_by_person_id === null ? null : ($ids[$version->made_by_person_id] ?? null);
            $files = array_map(static fn (DocumentVersionFileRecord $file): DocumentVersionFile => new DocumentVersionFile(
                self::publicId($file->document_file),
                $file->name,
                $file->file_type,
                $file->size_bytes,
                ($kept[$file->document_file] ?? null) === $file->stored_file,
            ), $held[$version->id] ?? []);

            return new DocumentVersion(
                $document->publicId(),
                $version->number,
                $version->title,
                $version->body,
                $files,
                $maker === null ? null : self::publicId($maker),
                $version->created_at,
            );
        }, $versions);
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
