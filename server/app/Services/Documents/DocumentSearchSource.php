<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchFieldType;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Documents\DocumentForAudience;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchAsk;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * Documents, for search (docs/design.md ADM-13, ADM-14, CNT-1, CNT-2, CNT-7): found by the title and the text of
 * the version each stands at. A search document holds those two, whether the document is retired and the set of
 * people it is shown to, which is the document's own, recorded facts all, and never a file.
 *
 * An admin who may see every document asks for every document, a retired one among them, which is past. Anyone
 * else signed in asks only for the documents that are not retired and are shown to everyone or to a set the
 * permission function says they are in, asked once for each set as the list of their documents asks, by
 * conditions the words cannot change. Each line is read from the document as it stands now and asked again of
 * the permission function in the same way, so a document retired or given another set since shows nothing.
 */
final readonly class DocumentSearchSource implements SearchSource
{
    /** What a search document's audience holds for a document shown to everyone. */
    public const string EVERYONE = 'everyone';

    /**
     * @param  DocumentVersions  $versions  The version each document stands at, and who may read it.
     * @param  PermissionAnswer  $permissions  Who may see every document, and who is in a document's set of people.
     */
    public function __construct(
        private DocumentVersions $versions,
        private PermissionAnswer $permissions,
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
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MessagesDocumentRead;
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
            SearchField::condition('audience', SearchFieldType::Text),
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
        return [(new Document)->auditRecordType(), (new DocumentVersion)->auditRecordType()];
    }

    /**
     * The document itself, or the document of a version.
     *
     * @param  ChangedRecord  $record  A document or a version.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        if ($record->type === (new Document)->auditRecordType()) {
            return [$record->publicId];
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
    public function ids(?string $after, int $limit): array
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
    public function documents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $records = array_values(Document::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
        $current = $this->versions->currentOf($records);
        $documents = [];
        foreach ($records as $document) {
            $version = $current[$document->id];
            $documents[] = new SearchDocument($document->public_id, [
                'title' => $version->title,
                'body' => $version->body,
                'retired' => $document->retired_at !== null,
                'audience' => self::audienceKey($this->versions->audienceOf($document, $version)),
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
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        $weights = [new SearchWeight('title', 2), new SearchWeight('body')];
        if ($this->seesAll($caller)) {
            return new SearchAsk($this->collection(), $words, $weights, [], $limit, $offset);
        }
        if ($caller->personId === null) {
            return null;
        }
        $audiences = [self::EVERYONE];
        foreach ($this->versions->oneForEachAudience() as $named) {
            if ($this->permissions->forRecord($caller, Permission::MessagesDocumentRead, $named) === true) {
                $audiences[] = self::audienceKey($named->audience);
            }
        }

        return new SearchAsk($this->collection(), $words, $weights, [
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
    public function lines(Caller $caller, array $hits): array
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
        /** @var array<string, bool> $reached Whether the caller is in each set, by its key. */
        $reached = [];
        $lines = [];
        foreach ($hits as $hit) {
            $document = $documents->get($hit->id);
            if (! $document instanceof Document) {
                continue;
            }
            $version = $current[$document->id];
            $retired = $document->retired_at !== null;
            $audience = $this->versions->audienceOf($document, $version);
            $seen = $all || (! $retired && ($audience === null
                || ($reached[self::audienceKey($audience)] ??= $this->permissions->forRecord($caller, Permission::MessagesDocumentRead, new DocumentForAudience($document, $version, $audience)) === true)));
            if ($seen) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($version->title, $hit->matched['title'] ?? []), null, $retired);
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
        return $this->permissions->holdsForEveryRecord($caller, Permission::MessagesDocumentViewAll) === true;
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
}
