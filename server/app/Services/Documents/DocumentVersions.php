<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentWriting;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The numbered versions of a document (docs/design.md CNT-4): the one place a version is written and the
 * files it held are read. Every change to a document is a version, with who made it: a change to its words or
 * its audience, and a file put on it, replaced or taken off, each write one holding the whole document as it
 * is after the change, its files included by name, type and size. The bytes of a file are kept only while
 * the document as it stands holds them, so a version that lists a file since replaced or removed says that
 * its bytes are not kept. A version is written by the document's own writers, {@see DocumentBook} and
 * {@see DocumentFiles}, under the lock on its document that each takes, so two changes at once are numbered one
 * after the other and neither is lost.
 */
final readonly class DocumentVersions
{
    /**
     * The version a document stands at: its newest.
     *
     * @param  Document  $document  The document.
     *
     * @throws \LogicException When it has none, which a document made here never lacks.
     */
    public function current(Document $document): DocumentVersion
    {
        return DocumentVersion::query()->where('document_id', $document->id)->orderByDesc('number')->first()
            ?? throw new \LogicException('A document is made with its first version.');
    }

    /**
     * Write the version after a document's newest, saying what that one says, for a change to the document's
     * files alone.
     *
     * @param  Document  $document  The document, locked in this transaction.
     * @param  ?Person  $by  The person making the change; null for an integration key.
     * @param  list<array{0: DocumentFile, 1: StoredFile}>  $files  The files the document holds after the change.
     */
    public function next(Document $document, ?Person $by, array $files): DocumentVersion
    {
        $current = $this->current($document);

        return $this->write($document, self::writingOf($current), $current->number + 1, $by, $files);
    }

    /**
     * Write a version of a document, with the files it holds.
     *
     * @param  Document  $document  The document, locked or new in this transaction.
     * @param  DocumentWriting  $writing  What it says and who it is for.
     * @param  int  $number  Its number.
     * @param  ?Person  $by  The person making it; null for an integration key.
     * @param  list<array{0: DocumentFile, 1: StoredFile}>  $files  The files the document holds as the version stands.
     */
    public function write(Document $document, DocumentWriting $writing, int $number, ?Person $by, array $files): DocumentVersion
    {
        $version = new DocumentVersion([
            'document_id' => $document->id,
            'number' => $number,
            'title' => $writing->title,
            'body' => $writing->body,
            'audience_set' => $writing->audience?->key->value,
            'audience_record' => $writing->audience?->recordId,
            'made_by_person_id' => $by?->id,
        ]);
        $version->save();
        foreach ($files as [$file, $stored]) {
            (new DocumentVersionFile([
                'document_version_id' => $version->id,
                'document_file' => $file->public_id,
                'name' => $file->name,
                'file_type' => $stored->file_type,
                'size_bytes' => $stored->size_bytes,
                'stored_file' => $stored->public_id,
            ]))->save();
        }

        return $version;
    }

    /**
     * The files each of some versions held, each version's in the order they were first put.
     *
     * @param  list<DocumentVersion>  $versions  The versions.
     * @return array<int, list<DocumentVersionFile>> By the versions' row keys; a version that held none has none.
     */
    public function filesOf(array $versions): array
    {
        $held = [];
        foreach ($versions as $version) {
            $held[$version->id] = [];
        }
        if ($held === []) {
            return [];
        }
        foreach (DocumentVersionFile::query()->whereIn('document_version_id', array_keys($held))->orderBy('id')->get() as $file) {
            $held[$file->document_version_id][] = $file;
        }

        return $held;
    }

    /**
     * What a version says and who it is for.
     *
     * @param  DocumentVersion  $version  The version.
     */
    public static function writingOf(DocumentVersion $version): DocumentWriting
    {
        return new DocumentWriting($version->title, $version->body, $version->audience());
    }

    /**
     * The version each of some documents stands at.
     *
     * @param  list<Document>  $documents  The documents.
     * @return array<int, DocumentVersion> By the documents' row keys.
     *
     * @throws \LogicException When a document has no version, which a document made here never lacks.
     */
    public function currentOf(array $documents): array
    {
        if ($documents === []) {
            return [];
        }
        $ids = array_map(static fn (Document $document): int => $document->id, $documents);
        $current = [];
        $query = DocumentVersion::query()->whereIn('document_id', $ids);
        self::newest($query->getQuery());
        foreach ($query->get() as $version) {
            $current[$version->document_id] = $version;
        }
        foreach ($ids as $id) {
            if (! isset($current[$id])) {
                throw new \LogicException('A document is made with its first version.');
            }
        }

        return $current;
    }

    /**
     * One document for each set of people a document is shown to now, with the version it stands at: so whether a
     * caller is in each such set can be asked once for each set, as the list of a caller's documents asks it.
     * Two statements, however many documents there are.
     *
     * @return list<DocumentForAudience>
     */
    public function oneForEachAudience(): array
    {
        $query = DocumentVersion::query()->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->whereNull('documents.retired_at')->whereNotNull('document_versions.audience_set')
            ->selectRaw('distinct on (document_versions.audience_set, document_versions.audience_record) document_versions.*')
            ->orderBy('document_versions.audience_set')->orderBy('document_versions.audience_record')->orderBy('document_versions.document_id');
        self::newest($query->getQuery());
        $versions = $query->get()->all();
        $documents = Document::query()->whereIn('id', array_map(static fn (DocumentVersion $version): int => $version->document_id, $versions))->get()->keyBy('id');
        $named = [];
        foreach ($versions as $version) {
            $document = $documents->get($version->document_id);
            $audience = $version->audience();
            if ($document instanceof Document && $audience !== null) {
                $named[] = new DocumentForAudience($document, $version, $audience);
            }
        }

        return $named;
    }

    /**
     * Keep a query of `document_versions` to the newest version of each document it reads: one no later version
     * follows. The query is changed in place.
     *
     * @param  QueryBuilder  $versions  The query.
     */
    public static function newest(QueryBuilder $versions): void
    {
        $versions->whereNotExists(static function (QueryBuilder $later): void {
            $later->from('document_versions as later_versions')
                ->whereColumn('later_versions.document_id', 'document_versions.document_id')
                ->whereColumn('later_versions.number', '>', 'document_versions.number');
        });
    }
}
