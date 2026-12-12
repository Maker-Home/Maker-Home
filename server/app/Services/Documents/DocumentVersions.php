<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Models\Files\StoredFile;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The numbered versions of a document (docs/design.md CNT-4, CNT-7): the one place a version is written and the
 * files it held are read. A new text of a document is a version, with who made it, and so is a file put on it,
 * replaced or taken off, each holding the document's title, body and files as they are after the change, its
 * files by name, type and size, and who made it: a person or an integration key, or neither for the system's own act. A version of a
 * document that must be signed may keep the day by which everyone who signed an earlier one signs it again. Who may read the document and whether it is listed are the document's and in
 * no version, and are read here too, so that a database whose migration that moves the audience onto the
 * document is pending is read as it was: there the audience is the newest version's, each new version carries
 * it on, and every document is listed ({@see DocumentInMenuColumn}). A version keeps its files whole: each names
 * the stored file that holds its bytes, which stays for as long as a version lists it, so a file since replaced
 * or removed is still read through every version that held it. A version is written by the document's own writers, {@see DocumentRepository} and
 * {@see DocumentFiles}, under the lock on its document that each takes, so two changes at once are numbered one
 * after the other and neither is lost.
 */
final readonly class DocumentVersions
{
    /**
     * @param  DocumentInMenuColumn  $properties  Whether a document keeps its own audience yet.
     * @param  DocumentSigningColumns  $signing  Whether a version keeps its day to sign again by yet.
     * @param  KeyColumns  $keyColumns  The pair of columns that keeps who made a version.
     */
    public function __construct(
        private DocumentInMenuColumn $properties,
        private DocumentSigningColumns $signing,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Whether the audience and the place in the menu are kept on the document: false while the migration
     * that moves them there is pending.
     */
    public function keptOnDocument(): bool
    {
        return $this->properties->isThere();
    }

    /**
     * Who may read a document: the set it names, or null for everyone. While the migration is pending, the
     * set its newest version names.
     *
     * @param  Document  $document  The document.
     * @param  DocumentVersion  $current  The version it stands at.
     *
     * @throws \ValueError When the stored set is not one the catalogue holds, which no write here makes.
     */
    public function audienceOf(Document $document, DocumentVersion $current): ?PeopleSetChoice
    {
        if ($this->properties->isThere()) {
            return $document->audience();
        }
        $set = $current->getAttribute('audience_set');
        $record = $current->getAttribute('audience_record');

        return is_string($set) ? new PeopleSetChoice(PeopleSetKey::from($set), is_string($record) ? $record : null) : null;
    }

    /**
     * Whether a document is listed on the portal's Documents list; every document is while the migration is
     * pending.
     *
     * @param  Document  $document  The document.
     */
    public function inMenuOf(Document $document): bool
    {
        return ! $this->properties->isThere() || $document->in_menu;
    }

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
     * Write the version after a document's newest, saying what that one says in the format it says it in, for
     * a change to the document's files alone.
     *
     * @param  Document  $document  The document, locked in this transaction.
     * @param  ActedBy  $by  Who makes the change: a person, an integration key, or the system.
     * @param  list<array{0: DocumentFile, 1: StoredFile}>  $files  The files the document holds after the change.
     */
    public function next(Document $document, ActedBy $by, array $files): DocumentVersion
    {
        $current = $this->current($document);

        return $this->write($document, self::writingOf($current), $current->number + 1, $by, $files, $this->audienceOf($document, $current), null, $current->body_format);
    }

    /**
     * Write a version of a document, with the files it holds.
     *
     * @param  Document  $document  The document, locked or new in this transaction.
     * @param  DocumentWriting  $writing  What it says.
     * @param  int  $number  Its number.
     * @param  ActedBy  $by  Who makes it: a person, an integration key, or the system. A key's act is refused
     *                       by its operation before it comes here while the column that keeps the key is pending.
     * @param  list<array{0: DocumentFile, 1: StoredFile}>  $files  The files the document holds as the version stands.
     * @param  ?PeopleSetChoice  $audience  Who may read the document, which the version carries only while the
     *                                      migration that moves the audience onto the document is pending, so no
     *                                      document becomes readable by everyone; null for everyone.
     * @param  ?string  $signAgainBy  The day by which everyone signs an agreement's version again, `Y-m-d`, which
     *                                its operation lets through only once the version keeps it; null for none.
     * @param  DocumentBodyFormat  $format  How it is drawn: as Markdown, as every text published now is,
     *                                      given as a PDF, with an empty body and no document files, whose file
     *                                      the caller keeps in the same transaction, or a link, whose writing
     *                                      names its address.
     *
     * @throws \LogicException When a day is given while the migration that keeps it is pending, or a writing
     *                         names an address exactly where the format is not a link.
     */
    public function write(Document $document, DocumentWriting $writing, int $number, ActedBy $by, array $files, ?PeopleSetChoice $audience, ?string $signAgainBy = null, DocumentBodyFormat $format = DocumentBodyFormat::Markdown): DocumentVersion
    {
        if (($format === DocumentBodyFormat::Link) !== ($writing->linkAddress !== null)) {
            throw new \LogicException('A link names its address, and nothing else does.');
        }
        $version = new DocumentVersion([
            'document_id' => $document->id,
            'number' => $number,
            'title' => $writing->title,
            'body' => $writing->body,
            // Every text published now is Markdown; an older one keeps its marks, and one moved from an agreement is plain.
            'body_format' => $format,
            'link_address' => $writing->linkAddress,
            ...$this->keyColumns->columns($by, 'document_versions', 'made'),
        ]);
        if ($this->signing->isThere()) {
            $version->setAttribute('sign_again_by', $signAgainBy);
        } elseif ($signAgainBy !== null) {
            throw new \LogicException('A day to sign again by is kept once the migration that keeps it has run.');
        }
        if (! $this->properties->isThere()) {
            $version->setAttribute('audience_set', $audience?->key->value);
            $version->setAttribute('audience_record', $audience?->recordId);
        }
        $version->save();
        foreach ($files as [$file, $stored]) {
            (new DocumentVersionFile([
                'document_version_id' => $version->id,
                'document_file' => $file->public_id,
                'name' => $file->name,
                'file_type' => $stored->file_type,
                'size_bytes' => $stored->size_bytes,
                'stored_file_id' => $stored->id,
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
     * One file a version held, by the id the file had on the document, which the version's body names it by; null
     * for an id that names no file of it.
     *
     * @param  DocumentVersion  $version  The version.
     * @param  string  $documentFileId  The id, exactly as sent.
     */
    public function fileOf(DocumentVersion $version, string $documentFileId): ?DocumentVersionFile
    {
        return DocumentVersionFile::query()->where('document_version_id', $version->id)->where('document_file', $documentFileId)->first();
    }

    /**
     * What a version says.
     *
     * @param  DocumentVersion  $version  The version.
     */
    public static function writingOf(DocumentVersion $version): DocumentWriting
    {
        return new DocumentWriting($version->title, $version->body, $version->link_address);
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
     * Three statements at most, however many documents there are.
     *
     * @return list<DocumentForAudience>
     */
    public function oneForEachAudience(): array
    {
        if (! $this->properties->isThere()) {
            return $this->oneForEachAudienceOfVersions();
        }
        $documents = Document::query()->whereNull('retired_at')->whereNotNull('audience_set')
            ->selectRaw('distinct on (audience_set, audience_record) documents.*')
            ->orderBy('audience_set')->orderBy('audience_record')->orderBy('id')->get()->all();
        $current = $this->currentOf(array_values($documents));
        $named = [];
        foreach ($documents as $document) {
            $audience = $document->audience();
            if ($audience !== null) {
                $named[] = new DocumentForAudience($document, $current[$document->id], $audience);
            }
        }

        return $named;
    }

    /**
     * One document for each set of people, as {@see oneForEachAudience()}, while the newest version of each still
     * names its set.
     *
     * @return list<DocumentForAudience>
     */
    private function oneForEachAudienceOfVersions(): array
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
            if (! $document instanceof Document) {
                continue;
            }
            $audience = $this->audienceOf($document, $version);
            if ($audience !== null) {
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
