<?php

declare(strict_types=1);

namespace App\Contracts\Search;

use App\Enums\Search\SearchConfigureResult;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchWriteResult;

/**
 * The search engine (docs/design.md ADM-13, D261): a service of the system's own, as the database is, that
 * keeps a copy of what can be found and answers a search of it. The core declares each collection with its
 * fields, writes and removes the documents, lists what is held to bring the copy back in step, counts
 * what a collection holds for an admin, and asks; the engine finds. One implementation speaks to the engine the system runs, and a test binds a fake.
 *
 * The copy is never the record. From an answer the core takes ids and the words that matched, and draws
 * every line from the record, through the operation that owns it, for the caller who asked. The engine
 * decides nothing about who finds what: the conditions of an ask are the server's, and the implementation
 * writes them in its engine's syntax with every value escaped, and the words typed apart from them, so no
 * words can loosen a condition. An ask answers ids of its own collection only, and no count.
 */
interface SearchEngine
{
    /**
     * Whether a search engine is set up on this server: its host and its key are in the server's
     * environment. Nothing is asked of the engine.
     */
    public function isSetUp(): bool;

    /**
     * Whether the engine is up and takes the key. Nothing is changed.
     *
     * @return true|Refusal A refusal with code `unavailable`, saying why in words for an admin.
     */
    public function checkAvailable(): true|Refusal;

    /**
     * Make a collection hold exactly its declared fields: make it where there is none, and make it again,
     * empty, where it holds other fields. Fitting it twice changes nothing the second time.
     *
     * @param  SearchCollection  $collection  The collection as declared.
     * @return SearchConfigureResult|Refusal A refusal with code `unavailable` when the engine cannot be reached or
     *                                       cannot do it now.
     */
    public function configure(SearchCollection $collection): SearchConfigureResult|Refusal;

    /**
     * Write documents to a fitted collection: each takes the place of the one with its id, whole, so
     * writing a document twice leaves one. A document the engine refuses (a value not of its field's type)
     * is named with why, and the others are written.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents, each id once.
     * @return SearchWriteResult|Refusal A refusal with code `notFound` for a collection not fitted, `unavailable`
     *                                   when the engine cannot take them now.
     */
    public function write(SearchCollection $collection, array $documents): SearchWriteResult|Refusal;

    /**
     * Remove documents by their ids. An id not held is no failure.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The documents' ids.
     * @return true|Refusal A refusal with code `notFound` for a collection not fitted, `unavailable` when the
     *                      engine cannot do it now.
     */
    public function delete(SearchCollection $collection, array $ids): true|Refusal;

    /**
     * The documents a collection holds, each with the digest written with it, in the byte order of their
     * ids, a page at a time.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before; null for the first page.
     * @param  int  $limit  The most to answer, from 1.
     * @return list<SearchHeld>|Refusal A refusal with code `notFound` for a collection not fitted,
     *                                  `unavailable` when the engine cannot list now.
     */
    public function list(SearchCollection $collection, ?string $after, int $limit): array|Refusal;

    /**
     * How many documents a collection holds now, as the engine counts them. Nothing is changed.
     *
     * @param  SearchCollection  $collection  The collection.
     * @return int|Refusal A refusal with code `notFound` for a collection not fitted, `unavailable` when the
     *                     engine cannot say now.
     */
    public function count(SearchCollection $collection): int|Refusal;

    /**
     * Answer several asks, in their order. An ask that fails, a collection not fitted among the causes,
     * fails alone, as a refusal in its place, and the others are answered.
     *
     * @param  list<SearchQuery>  $asks  The asks, at least one.
     * @return list<SearchFound|Refusal>|Refusal One answer for each ask, in order; a refusal with code
     *                                           `unavailable` in place of them all when the engine cannot
     *                                           be reached.
     */
    public function search(array $asks): array|Refusal;

    /**
     * Remove every collection the engine keeps for this system but those named: what a group renamed or
     * taken away left, which would otherwise keep its copy of records no one reads. A collection the engine
     * keeps for anything else is never touched.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     * @return int|Refusal How many collections were removed; a refusal with code `unavailable` when the
     *                     engine cannot list or remove them now.
     */
    public function deleteOthers(array $kept): int|Refusal;
}
