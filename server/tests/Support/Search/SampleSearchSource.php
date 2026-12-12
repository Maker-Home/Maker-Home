<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * A source of search for a test that needs one added and asks little of it (docs/design.md ADM-13): it
 * answers the group it is given, keeps a collection of one searched name, watches no type of record,
 * should have no document, asks for every caller, and draws no line.
 */
final readonly class SampleSearchSource implements SearchSource
{
    /**
     * @param  SearchGroup  $group  The group it answers.
     * @param  list<Permission>  $permissions  The permissions its group asks.
     */
    public function __construct(private SearchGroup $group, private array $permissions = [Permission::SystemSearchView, Permission::SystemSearchMineView]) {}

    /**
     * The group it was given.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return $this->group;
    }

    /**
     * The permissions it was given.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->permissions;
    }

    /**
     * A collection of one searched name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('sample'.ucfirst($this->group->value), [SearchField::searchedText('name')]);
    }

    /**
     * No type.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [];
    }

    /**
     * No document.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [];
    }

    /**
     * No id.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        return [];
    }

    /**
     * No document.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        return [];
    }

    /**
     * An ask of the name, for every caller.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): SearchQuery
    {
        return new SearchQuery($this->collection(), $words, [new SearchWeight('name')], [], $limit, $offset);
    }

    /**
     * No line.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        return [];
    }
}
