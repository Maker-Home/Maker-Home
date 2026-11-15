<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\SearchAbility;
use App\Enums\Integrations\SearchFitOutcome;
use App\Support\Refusal;

/**
 * The `searchInterface` capability (docs/design.md section 6.2, ADM-13, D212): keeps a copy of what can be
 * found and answers a search of it. The core declares each collection with its fields, writes and removes
 * the documents, lists what is held to bring the copy back in step, and asks; the engine finds. Whether it
 * forgives typing mistakes, says which words matched, and makes a narrow key are its declared abilities
 * ({@see SearchAbility}).
 *
 * The copy is never the record. From an answer the core takes ids and the words that matched, and draws
 * every line from the record, through the operation that owns it, for the caller who asked. A plugin
 * decides nothing about who finds what: the conditions of an ask are the server's, and the plugin writes
 * them in its engine's syntax with every value escaped, and the words typed apart from them, so no words
 * can loosen a condition. An ask answers ids of its own collection only, and no count.
 */
interface SearchInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Make a collection hold exactly its declared fields: make it where there is none, and make it again,
     * empty, where it holds other fields. Fitting it twice changes nothing the second time.
     *
     * @param  SearchCollection  $collection  The collection as declared.
     * @return SearchFitOutcome|Refusal A refusal with code `unavailable` when the engine cannot be reached or
     *                                  cannot do it now.
     */
    public function fit(SearchCollection $collection): SearchFitOutcome|Refusal;

    /**
     * Write documents to a fitted collection: each takes the place of the one with its id, whole, so
     * writing a document twice leaves one. A document the engine refuses (a value not of its field's type)
     * is named with why, and the others are written.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents, each id once.
     * @return SearchWritten|Refusal A refusal with code `notFound` for a collection not fitted, `unavailable`
     *                               when the engine cannot take them now.
     */
    public function write(SearchCollection $collection, array $documents): SearchWritten|Refusal;

    /**
     * Remove documents by their ids. An id not held is no failure.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The documents' ids.
     * @return true|Refusal A refusal with code `notFound` for a collection not fitted, `unavailable` when the
     *                      engine cannot do it now.
     */
    public function remove(SearchCollection $collection, array $ids): true|Refusal;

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
    public function held(SearchCollection $collection, ?string $after, int $limit): array|Refusal;

    /**
     * Answer several asks, in their order. An ask that fails, a collection not fitted among the causes,
     * fails alone, as a refusal in its place, and the others are answered.
     *
     * @param  list<SearchAsk>  $asks  The asks, at least one.
     * @return list<SearchFound|Refusal>|Refusal One answer for each ask, in order; a refusal with code
     *                                           `unavailable` in place of them all when the engine cannot
     *                                           be reached.
     */
    public function find(array $asks): array|Refusal;

    /**
     * Make, with the engine's first key, a key that may make, fill, search and remove the collections this
     * plugin writes and may not make keys, and answer it. Only a plugin that declares it makes a narrow key
     * is asked. The first key is used for this call alone and kept nowhere.
     *
     * @param  string  $firstKey  The engine's first key.
     * @return string|Refusal The narrow key; a refusal with code `unavailable` when the engine cannot be
     *                        reached or refuses the first key.
     */
    public function narrowKey(#[\SensitiveParameter] string $firstKey): string|Refusal;
}
