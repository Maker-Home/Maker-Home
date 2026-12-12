<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\Search\SearchEngine;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchQuery;

/**
 * The search engine of a server that has none set up (docs/design.md ADM-13, D261): its host name or its
 * key is empty in the server's environment. It is a state of the server, not a part still to be built:
 * the server starts, no copy is kept, and every call is answered that search is not set up, with nothing
 * asked of any engine.
 */
final readonly class NoSearchEngine implements SearchEngine
{
    /** What a person reads where search is not set up. */
    public const string NOT_SET_UP = 'Search is not set up yet.';

    /**
     * @param  string  $missingVariable  The variable of the server's environment that keeps search from
     *                                   being set up ({@see SearchEngineConfiguration::missingVariable()}).
     */
    public function __construct(
        private string $missingVariable,
    ) {}

    /**
     * Search is not set up.
     */
    #[\Override]
    public function isSetUp(): bool
    {
        return false;
    }

    /**
     * Refused: there is no engine to answer. The refusal names the variable to set, for the admin who
     * checks how search stands on this server.
     */
    #[\Override]
    public function checkAvailable(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "Search is not set up yet: set {$this->missingVariable} in the server's environment.", 'This server has no search engine set up.');
    }

    /**
     * Refused: there is no engine to fit a collection at.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function configure(SearchCollection $collection): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine to write to.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine to remove from.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     */
    #[\Override]
    public function delete(SearchCollection $collection, array $ids): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine that holds anything.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     */
    #[\Override]
    public function list(SearchCollection $collection, ?string $after, int $limit): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine that holds anything to count.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    #[\Override]
    public function count(SearchCollection $collection): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine to ask.
     *
     * @param  list<SearchQuery>  $asks  The asks.
     */
    #[\Override]
    public function search(array $asks): Refusal
    {
        return self::refusal();
    }

    /**
     * Refused: there is no engine that keeps a collection.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     */
    #[\Override]
    public function deleteOthers(array $kept): Refusal
    {
        return self::refusal();
    }

    /**
     * The refusal of every call: search is not set up.
     */
    public static function refusal(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, self::NOT_SET_UP, 'This server has no search engine set up.');
    }
}
