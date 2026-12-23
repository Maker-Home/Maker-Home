<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchFieldType;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Programs\ProgramDocument;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Audit\ChangedRecord;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use Psr\Clock\ClockInterface;

/**
 * Documents, for search (ADM-13, ADM-14, CNT-1, CNT-2, CNT-7): found by the title and the text of the version
 * each stands at.
 *
 * A search document holds those two, whether the document is retired and the set of people it is shown to,
 * which is the document's own, recorded facts all, and never a file; for a set read with its document, such as
 * the people registered for a session of its program, it holds the programs the document goes with in its
 * place, kept current as a program's list of documents changes. An admin who may see every document asks for
 * every document, a retired one among them, which is past. Anyone else signed in asks only for the documents
 * that are not retired and are shown to everyone, to a set the permission function says they are in, asked once
 * for each set, or to the people registered for a class of a program the person reaches, those programs worked
 * out once, by conditions the words cannot change. Each line is read from the document as it stands now and
 * asked of the documents' reading rule again for the whole page at once ({@see ReadableDocuments::among()}), so
 * a document retired or given another set since shows nothing.
 */
final readonly class DocumentSearchSource implements SearchSource
{
    /** What a search document's audience holds for a document shown to everyone. */
    public const string EVERYONE = 'everyone';

    /**
     * @param  DocumentVersions  $versions  The version each document stands at, and who may read it.
     * @param  Authorizer  $permissions  Who may see every document, and who is in a document's set of people.
     * @param  ReadableDocuments  $readable  Which of the documents found the caller may read.
     * @param  PeopleSets  $sets  The programs a document for the people registered for its program follows, and those a person reaches.
     * @param  PersonRepository  $people  The caller's person.
     * @param  ClockInterface  $clock  The moment a person's programs are read at.
     */
    public function __construct(
        private DocumentVersions $versions,
        private Authorizer $permissions,
        private ReadableDocuments $readable,
        private PeopleSets $sets,
        private PersonRepository $people,
        private ClockInterface $clock,
    ) {}

    /**
     * Documents.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Documents;
    }

    /**
     * The permission its group asks, whose area a personal token its person narrowed must be given for the
     * group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MessagesDocumentMineView];
    }

    /**
     * The title and the text, searched, and whether it is retired and whom it is shown to, to hold an ask to.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('documents', [
            SearchField::searchedText('title'),
            SearchField::searchedText('body'),
            SearchField::condition('retired', SearchFieldType::Boolean),
            SearchField::condition('audience', SearchFieldType::TextList),
        ]);
    }

    /**
     * A document, and its versions, the newest of which a search document copies.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Document)->getAuditRecordType(), (new DocumentVersion)->getAuditRecordType(), (new ProgramDocument)->getAuditRecordType()];
    }

    /**
     * The document itself, or the document of a version.
     *
     * @param  ChangedRecord  $record  A document or a version.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        if ($record->type === (new Document)->getAuditRecordType()) {
            return [$record->publicId];
        }
        if ($record->type === (new ProgramDocument)->getAuditRecordType()) {
            return array_values(array_map(strval(...), Document::query()->whereIn('id', ProgramDocument::query()->where('public_id', $record->publicId)->select('document_id'))->pluck('public_id')->all()));
        }

        return array_values(array_map(strval(...), Document::query()->whereIn('id', DocumentVersion::query()->where('public_id', $record->publicId)->select('document_id'))->pluck('public_id')->all()));
    }

    /**
     * Every document, retired ones among them, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Document::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each document's title and text as the version it stands at gives them, whether it is retired, and whom
     * it is shown to.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $records = array_values(Document::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
        $current = $this->versions->currentOf($records);
        $audiences = [];
        $followed = [];
        foreach ($records as $document) {
            $audience = $this->versions->audienceOf($document, $current[$document->id]);
            $audiences[$document->id] = $audience;
            if ($audience !== null && $audience->key->readsWithDocument()) {
                $followed[$audience->key->value]['choice'] = $audience;
                $followed[$audience->key->value]['documents'][] = $document;
            }
        }
        $followedBy = [];
        foreach ($followed as $key => $alike) {
            foreach ($this->sets->recordsOfDocuments($alike['choice'], $alike['documents']) as $documentKey => $recordIds) {
                $followedBy[$documentKey] = array_map(static fn (string $recordId): string => self::followedKey($key, $recordId), $recordIds);
            }
        }
        $documents = [];
        foreach ($records as $document) {
            $version = $current[$document->id];
            $audience = $audiences[$document->id];
            $documents[] = new SearchDocument($document->public_id, [
                'title' => $version->title,
                'body' => $version->body,
                'retired' => $document->retired_at !== null,
                'audience' => $audience !== null && $audience->key->readsWithDocument() ? ($followedBy[$document->id] ?? []) : [self::audienceKey($audience)],
            ]);
        }

        return $documents;
    }

    /**
     * Every document for an admin who may see every document; for anyone else signed in, the documents not retired
     * that are shown to everyone or to a set they are in.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        $weights = [new SearchWeight('title', 2), new SearchWeight('body')];
        if ($this->seesAll($caller)) {
            return new SearchQuery($this->collection(), $words, $weights, [], $limit, $offset);
        }
        if ($caller->personId === null) {
            return null;
        }
        $audiences = [self::EVERYONE];
        $person = null;
        foreach ($this->versions->oneForEachAudience() as $named) {
            if ($named->audience->key->readsWithDocument()) {
                // Who reads one of these follows the document's programs: the condition names the programs the
                // person reaches, worked out once, and each line found is asked of the permission function again.
                if (TokenChoice::admits($caller, Permission::MessagesDocumentMineView, false) && ($person ??= $this->people->find($caller->personId->value)) !== null) {
                    foreach ($this->sets->listRecordsContainingPerson($named->audience, $person, \DateTimeImmutable::createFromInterface($this->clock->now())) as $recordId) {
                        $audiences[] = self::followedKey($named->audience->key->value, $recordId);
                    }
                }

                continue;
            }
            if ($this->permissions->checkRecord($caller, Permission::MessagesDocumentMineView, $named) === true) {
                $audiences[] = self::audienceKey($named->audience);
            }
        }

        return new SearchQuery($this->collection(), $words, $weights, [
            SearchCondition::equals('retired', false),
            SearchCondition::oneOf('audience', $audiences),
        ], $limit, $offset);
    }

    /**
     * A line for each document found that the caller may see as it stands now, by its title: past where it is
     * retired, which only an admin who may see every document is shown.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === []) {
            return [];
        }
        $all = $this->seesAll($caller);
        if (! $all && $caller->personId === null) {
            return [];
        }
        $documents = Document::query()->whereIn('public_id', array_map(static fn (SearchHit $hit): string => $hit->id, $hits))->get()->keyBy('public_id');
        $current = $this->versions->currentOf(array_values($documents->all()));
        $seen = [];
        foreach ($all ? array_values($documents->all()) : $this->readable->among($caller, array_values($documents->all()), $current) as $document) {
            $seen[$document->id] = true;
        }
        $lines = [];
        foreach ($hits as $hit) {
            $document = $documents->get($hit->id);
            if ($document instanceof Document && isset($seen[$document->id])) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($current[$document->id]->title, $hit->matched['title'] ?? []), null, $document->retired_at !== null);
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may see every document.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesAll(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MessagesDocumentView) === true;
    }

    /**
     * What a search document's audience holds for a set of people: {@see EVERYONE} for none, and otherwise the
     * set's key and the record it names.
     *
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private static function audienceKey(?PeopleSetChoice $audience): string
    {
        return $audience === null ? self::EVERYONE : $audience->key->value.'/'.($audience->recordId ?? '');
    }

    /**
     * What a search document's audience holds for each record a set read with its document follows, such as each
     * program of a document for the people registered for its program: the set's key and the record's id, so a
     * caller's ask names the records they reach and grows with those, never with the documents.
     *
     * @param  string  $set  The set's key.
     * @param  string  $recordId  The record's public id.
     */
    private static function followedKey(string $set, string $recordId): string
    {
        return $set.'//'.$recordId;
    }
}
