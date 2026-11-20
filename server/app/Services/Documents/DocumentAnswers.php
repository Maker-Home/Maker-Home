<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Http\Resources\Documents\DocumentAudience;
use App\Http\Resources\Documents\DocumentFile;
use App\Http\Resources\Documents\DocumentSigning;
use App\Http\Resources\Documents\DocumentVersion;
use App\Http\Resources\Documents\DocumentVersionFile;
use App\Http\Resources\Documents\DocumentYours;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Models\Documents\DocumentVersionFile as DocumentVersionFileRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PublicId;

/**
 * The answers of the documents tag (docs/design.md CNT-1, CNT-4, CNT-7, API-25), built in one place from the
 * records: the title and the body of the version a document stands at, who may read it and whether it is listed
 * from the document, whether it must be signed and on what terms, and what the document is to the caller. A document has one shape for every caller, its
 * read, a row of its list and every write to it.
 */
final readonly class DocumentAnswers
{
    /**
     * @param  DocumentBook  $book  The documents and their versions.
     * @param  DocumentFiles  $files  The documents' files.
     * @param  DocumentVersions  $versions  The files each version held, and who may read each document.
     * @param  IntegrationKeyService  $keys  The public ids of the keys that made versions.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentFiles $files,
        private DocumentVersions $versions,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * A document as its read gives it to the caller, with its body and its files.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Document  $document  The document.
     * @param  ?DocumentVersionRecord  $current  The version it stands at, where the caller has it.
     */
    public function one(Caller $caller, Document $document, ?DocumentVersionRecord $current = null): DocumentAnswer
    {
        $current ??= $this->book->current($document);
        $files = [];
        foreach ($this->files->of($document) as [$file, $stored]) {
            $files[] = DocumentFile::of($file, $stored);
        }
        $audience = $this->versions->audienceOf($document, $current);
        $inUse = $this->book->readsEvery($caller) ? $this->book->audienceInUse($audience) : null;

        return $this->answer($document, $current, $audience, $inUse, $this->book->mayChange($caller, $document), $current->body, $files, $current->body_format);
    }

    /**
     * Documents in a list, as its rows give them to the caller, without their bodies or files. Whether each
     * audience can still be chosen is worked out only for a caller who reads every document, once for each
     * audience among them. Whether the caller may change a document hangs only on whether it must be signed and
     * whether it is retired, so the permission function is asked once for a document that must be signed and
     * once for one that need not.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @return list<DocumentAnswer>
     */
    public function rows(Caller $caller, array $documents): array
    {
        $current = $this->book->currentOf($documents);
        $everyDocument = $this->book->readsEvery($caller);
        $inUse = [];
        $mayChange = [];

        return array_map(function (Document $document) use ($caller, $current, $everyDocument, &$inUse, &$mayChange): DocumentAnswer {
            $audience = $this->versions->audienceOf($document, $current[$document->id]);
            $audienceInUse = $everyDocument ? ($inUse[self::keyOf($audience)] ??= $this->book->audienceInUse($audience)) : null;
            $changes = $document->retired_at === null && ($mayChange[$document->mustBeSigned() ? 'signed' : 'unsigned'] ??= $this->book->mayChange($caller, $document));

            return $this->answer($document, $current[$document->id], $audience, $audienceInUse, $changes, null, null);
        }, $documents);
    }

    /**
     * The answer for a document standing at a version.
     *
     * @param  Document  $document  The document.
     * @param  DocumentVersionRecord  $current  The version it stands at.
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     * @param  ?bool  $audienceInUse  Whether the audience can still be chosen; null where it was not worked out.
     * @param  bool  $mayChange  Whether the caller may change the document, retired or not.
     * @param  ?string  $body  Its body; null for a row.
     * @param  ?list<DocumentFile>  $files  Its files; null for a row.
     * @param  ?DocumentBodyFormat  $bodyFormat  How its body is drawn; null for a row.
     */
    private function answer(Document $document, DocumentVersionRecord $current, ?PeopleSetChoice $audience, ?bool $audienceInUse, bool $mayChange, ?string $body, ?array $files, ?DocumentBodyFormat $bodyFormat = null): DocumentAnswer
    {
        $retired = $document->retired_at !== null;

        return new DocumentAnswer(
            $document->publicId(),
            $current->title,
            $current->number,
            $current->created_at,
            DocumentAudience::of($audience),
            ! $retired && $this->versions->inMenuOf($document),
            DocumentSigning::of($document),
            $document->retired_at,
            new DocumentYours($mayChange && ! $retired),
            $audienceInUse,
            $body,
            $bodyFormat,
            $files,
        );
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
        // A version read while the migration that keeps the key is pending has no such column, and names no key.
        $keyIds = $this->keys->publicIdsOf(array_map(static fn (DocumentVersionRecord $version): ?int => $version->made_by_integration_key_id, $versions));
        $held = $this->versions->filesOf($versions);
        $kept = [];
        foreach ($this->files->of($document) as [$file, $stored]) {
            $kept[$file->public_id] = $stored->public_id;
        }

        return array_map(static function (DocumentVersionRecord $version) use ($document, $ids, $keyIds, $held, $kept): DocumentVersion {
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
                $version->body_format,
                $files,
                $maker === null ? null : self::publicId($maker),
                $version->made_by_integration_key_id === null ? null : ($keyIds[$version->made_by_integration_key_id] ?? null),
                $version->sign_again_by,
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
