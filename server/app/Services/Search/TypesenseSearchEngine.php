<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\OwnServiceHttp;
use App\Contracts\Search\SearchEngine;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Enums\Search\SearchConfigureResult;
use App\Enums\Search\SearchFieldType;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchField;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchWeight;
use App\Support\Search\SearchWriteResult;

/**
 * Search through Typesense (docs/design.md ADM-13, D212, D261), the search engine the system runs beside
 * the server on its own network, reached only through {@see OwnServiceHttp}, at the host and port of the
 * server's environment, with the key from there, which is the engine's own.
 *
 * A collection is kept at the engine under the name `mh_` and the core's name, so the system's own
 * collections are told apart from anything else the engine holds. Its fields are the declared
 * ones, each optional, and it carries the digest of the declaration in its metadata, so fitting it again
 * tells a collection that holds the declared fields from one that holds others. Every document carries
 * the digest written with it in a field the engine keeps and does not index, `mh_digest`, which no
 * declared field can be named, since a declared name holds no underscore.
 *
 * It writes with the engine's import call, replacing each document whole, with values of another type
 * than their field's refused rather than changed, and reads each line's result; it removes with a
 * filter on ids; it lists what is held with the export call, sorted here into the byte order of the ids;
 * it counts what a collection holds from the engine's record of the collection; and it finds with one multi-search, the words of each ask in the body of the call, apart from its
 * conditions ({@see TypesenseFilter}), every word needed, a word's beginning found, and typing mistakes
 * forgiven only in a field that says so, so never in an id. From a hit it takes the id and the words
 * that matched, and nothing else; it never answers the engine's count. The minus the engine reads before
 * a word as an exclusion is taken off, since words that are only exclusions the engine answers as its ask
 * for everything; and words that hold no letter or digit find nothing, so no ask becomes that ask.
 *
 * A refusal or a fault carries no key and nothing a document holds.
 */
final readonly class TypesenseSearchEngine implements SearchEngine
{
    /** The prefix of every collection the server keeps at the engine. */
    public const string PREFIX = 'mh_';

    /** The field every document carries its digest in. */
    public const string DIGEST_FIELD = 'mh_digest';

    /** The key in a collection's metadata that holds the digest of its declared fields. */
    public const string FIELDS_METADATA = 'mhFields';

    /** The seconds any other call may take. */
    private const int CALL_SECONDS = 30;

    /** How many ids one removal names. */
    private const int REMOVE_BATCH = 100;

    /** The most typing mistakes the engine forgives in a word, where a field forgives any. */
    private const int TYPOS_FORGIVEN = 2;

    /** The digest listed for a document held without one, which differs from every real digest. */
    private const string NO_DIGEST = 'none';

    /** The pattern of a document's id. */
    private const string ID_PATTERN = '/^[A-Za-z0-9_-]{1,'.SearchDocument::ID_MAX_LENGTH.'}\z/';

    /**
     * @param  SearchEngineConfiguration  $configuration  Where the engine is, and its key.
     * @param  OwnServiceHttp  $http  The one way to the engine.
     * @param  SettingsReader  $settings  How long one search may take.
     * @param  SearchCircuitBreaker  $breaker  Whether the engine is asked at all while it does not answer.
     */
    public function __construct(
        private SearchEngineConfiguration $configuration,
        private OwnServiceHttp $http,
        private SettingsReader $settings,
        private SearchCircuitBreaker $breaker,
    ) {}

    /**
     * Search is set up: this engine is bound only where the server's environment gives its host and key.
     */
    #[\Override]
    public function isSetUp(): true
    {
        return true;
    }

    /**
     * Ask whether the engine is up, then ask it for a collection no one makes, which proves the key: a
     * key it takes is answered that there is none, and a key it does not take is refused. Nothing is
     * changed.
     *
     * @return true|Refusal A refusal with code `unavailable`, or `addressRefused` for an address that may
     *                      not be called, saying why in words for an admin.
     */
    #[\Override]
    public function checkAvailable(): true|Refusal
    {
        $health = $this->call(HttpMethod::Get, '/health', null, self::CALL_SECONDS, false);
        if ($health instanceof Refusal) {
            return $health->code === RefusalCode::AddressRefused ? $health : self::notAnswering('The search engine could not be reached.');
        }
        if (! $health->succeeded() || (self::decoded($health->body)['ok'] ?? null) !== true) {
            return self::notAnswering('The search engine answered that it is not ready. Try again in a minute.');
        }
        $probe = $this->call(HttpMethod::Get, '/collections/'.self::PREFIX.'selfTest', null, self::CALL_SECONDS);
        if ($probe instanceof Refusal) {
            return self::notAnswering('The search engine could not be reached.');
        }
        if ($probe->status === 401 || $probe->status === 403) {
            return self::notAnswering('The search engine is up and refused the key. Check that the server\'s search key is the engine\'s own.');
        }
        if ($probe->status !== 404 && ! $probe->succeeded()) {
            return self::notAnswering('The search engine is up and could not answer. Try again in a minute.');
        }

        return true;
    }

    /**
     * Make the collection hold exactly the declared fields.
     *
     * @param  SearchCollection  $collection  The collection.
     * @return SearchConfigureResult|Refusal A refusal with code `unavailable`.
     */
    #[\Override]
    public function configure(SearchCollection $collection): SearchConfigureResult|Refusal
    {
        $path = '/collections/'.self::name($collection);
        $held = $this->call(HttpMethod::Get, $path, null, self::CALL_SECONDS);
        if ($held instanceof Refusal) {
            return $held;
        }
        if ($held->succeeded()) {
            $metadata = self::decoded($held->body)['metadata'] ?? null;
            if (is_array($metadata) && ($metadata[self::FIELDS_METADATA] ?? null) === $collection->fieldsDigest()) {
                return SearchConfigureResult::Unchanged;
            }
            $dropped = $this->call(HttpMethod::Delete, $path, null, self::CALL_SECONDS);
            if ($dropped instanceof Refusal) {
                return $dropped;
            }
            if (! $dropped->succeeded() && $dropped->status !== 404) {
                return self::unavailable($dropped, 'drop a collection');
            }
        } elseif ($held->status !== 404) {
            return self::unavailable($held, 'read a collection');
        }
        $made = $this->call(HttpMethod::Post, '/collections', self::json(self::schema($collection)), self::CALL_SECONDS);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (! $made->succeeded()) {
            return self::unavailable($made, 'make a collection');
        }

        return $held->succeeded() ? SearchConfigureResult::Remade : SearchConfigureResult::Made;
    }

    /**
     * Write documents, each replacing the one with its id whole. A document with a field the collection
     * does not declare is refused here; one whose value the engine refuses is named with the engine's
     * reason.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     * @return SearchWriteResult|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWriteResult|Refusal
    {
        $refused = [];
        $sent = [];
        $lines = [];
        foreach ($documents as $document) {
            $undeclared = array_values(array_filter(array_map(strval(...), array_keys($document->fields)), static fn (string $name): bool => $collection->field($name) === null));
            if ($undeclared !== []) {
                $refused[$document->id] = 'The collection declares no field '.$undeclared[0].'.';

                continue;
            }
            $sent[] = $document->id;
            $lines[] = self::json(['id' => $document->id, ...$document->fields, self::DIGEST_FIELD => $document->digest()]);
        }
        if ($lines === []) {
            return new SearchWriteResult($refused);
        }
        $response = $this->call(HttpMethod::Post, '/collections/'.self::name($collection).'/documents/import?'.http_build_query(['action' => 'upsert', 'dirty_values' => 'reject']), implode("\n", $lines), self::CALL_SECONDS, true, 'text/plain');
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->status === 404) {
            return self::notFitted();
        }
        if (! $response->succeeded()) {
            return self::unavailable($response, 'import documents');
        }
        $results = self::lines($response->body);
        if (count($results) !== count($sent)) {
            return new Refusal(RefusalCode::Unavailable, 'The search engine could not take the documents now.', 'The engine answered an import with '.count($results).' lines for '.count($sent).' documents.');
        }
        foreach ($results as $index => $result) {
            if (($result['success'] ?? null) !== true) {
                $error = is_string($result['error'] ?? null) && trim($result['error']) !== '' ? trim($result['error']) : 'no reason given';
                $refused[$sent[$index]] = mb_substr('The search engine refused the document: '.$error, 0, SearchWriteResult::REASON_MAX_LENGTH);
            }
        }

        return new SearchWriteResult($refused);
    }

    /**
     * Remove documents by a filter on their ids, a batch at a time. An id that is not of a document's
     * form cannot be held, and is passed over.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<string>  $ids  The ids.
     * @return true|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function delete(SearchCollection $collection, array $ids): true|Refusal
    {
        $plain = array_values(array_unique(array_filter($ids, static fn (string $id): bool => preg_match(self::ID_PATTERN, $id) === 1)));
        foreach (array_chunk($plain, self::REMOVE_BATCH) as $batch) {
            $response = $this->call(HttpMethod::Delete, '/collections/'.self::name($collection).'/documents?'.http_build_query(['filter_by' => TypesenseFilter::ids($batch), 'batch_size' => self::REMOVE_BATCH]), null, self::CALL_SECONDS);
            if ($response instanceof Refusal) {
                return $response;
            }
            if ($response->status === 404) {
                return self::notFitted();
            }
            if (! $response->succeeded()) {
                return self::unavailable($response, 'remove documents');
            }
        }

        return true;
    }

    /**
     * What the collection holds, from the export of each document's id and digest, in the byte order of
     * the ids, a page at a time. The engine exports in an order of its own, so each page reads the
     * whole export; at the size the system's collections have that is a few megabytes at most. The export is
     * read a line at a time, and only the ids after the one given are kept, so a page holds no more than
     * the export's text and its own ids; a catch-up asks a whole window as one page ({@see SearchCopy}).
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<SearchHeld>|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function list(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        $response = $this->call(HttpMethod::Get, '/collections/'.self::name($collection).'/documents/export?'.http_build_query(['include_fields' => 'id,'.self::DIGEST_FIELD]), null, self::CALL_SECONDS);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->status === 404) {
            return self::notFitted();
        }
        if (! $response->succeeded()) {
            return self::unavailable($response, 'export documents');
        }
        $digests = [];
        $body = $response->body;
        for ($text = strtok($body, "\r\n"); $text !== false; $text = strtok("\r\n")) {
            if (trim($text) === '') {
                continue;
            }
            $line = self::decoded($text);
            $id = $line['id'] ?? null;
            if (is_string($id) && $id !== '' && ($after === null || strcmp($id, $after) > 0)) {
                $digest = $line[self::DIGEST_FIELD] ?? null;
                $digests[$id] = is_string($digest) && $digest !== '' ? $digest : self::NO_DIGEST;
            }
        }
        $ids = array_map(strval(...), array_keys($digests));
        usort($ids, strcmp(...));

        return array_map(static fn (string $id): SearchHeld => new SearchHeld($id, $digests[$id]), array_slice($ids, 0, max(1, $limit)));
    }

    /**
     * How many documents the collection holds, as the engine's own record of the collection counts them.
     *
     * @param  SearchCollection  $collection  The collection.
     * @return int|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function count(SearchCollection $collection): int|Refusal
    {
        $response = $this->call(HttpMethod::Get, '/collections/'.self::name($collection), null, self::CALL_SECONDS);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->status === 404) {
            return self::notFitted();
        }
        if (! $response->succeeded()) {
            return self::unavailable($response, 'read a collection');
        }
        $count = self::decoded($response->body)['num_documents'] ?? null;
        if (! is_int($count) || $count < 0) {
            return new Refusal(RefusalCode::Unavailable, 'Search is not working right now.', 'The engine answered a collection with no count of its documents.');
        }

        return $count;
    }

    /**
     * Answer the asks with one multi-search. An ask whose conditions cannot be written safely, or that
     * the engine fails, fails alone.
     *
     * @param  list<SearchQuery>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal A refusal with code `unavailable` in place of them all.
     */
    #[\Override]
    public function search(array $asks): array|Refusal
    {
        $answers = [];
        $searches = [];
        foreach ($asks as $index => $ask) {
            $search = self::searchOne($ask);
            if ($search instanceof Refusal || $search instanceof SearchFound) {
                $answers[$index] = $search;

                continue;
            }
            $searches[$index] = $search;
        }
        if ($searches !== []) {
            $response = $this->call(HttpMethod::Post, '/multi_search', self::json(['searches' => array_values($searches)]), $this->settings->integer(SearchSettings::FIND_SECONDS));
            if ($response instanceof Refusal) {
                return $response;
            }
            if (! $response->succeeded()) {
                return self::unavailable($response, 'search');
            }
            $results = self::decoded($response->body)['results'] ?? null;
            if (! is_array($results) || ! array_is_list($results) || count($results) !== count($searches)) {
                return new Refusal(RefusalCode::Unavailable, 'Search is not working right now.', 'The engine answered a multi-search with another number of results than searches.');
            }
            foreach (array_keys($searches) as $place => $index) {
                $result = $results[$place];
                $answers[$index] = is_array($result) ? self::found($asks[$index], $result) : self::askFailed('The engine answered a search with something that is not a result.');
            }
        }
        ksort($answers);

        return array_values($answers);
    }

    /**
     * Remove each collection whose name begins with this system's prefix and is none of those named. The
     * engine lists its collections in one call; one removed meanwhile is no failure.
     *
     * @param  list<string>  $kept  The names of the collections declared now.
     * @return int|Refusal A refusal with code `unavailable`.
     */
    #[\Override]
    public function deleteOthers(array $kept): int|Refusal
    {
        $listed = $this->call(HttpMethod::Get, '/collections', null, self::CALL_SECONDS);
        if ($listed instanceof Refusal) {
            return $listed;
        }
        if (! $listed->succeeded()) {
            return self::unavailable($listed, 'list the collections');
        }
        $keptNames = array_flip(array_map(static fn (string $name): string => self::PREFIX.$name, $kept));
        $removed = 0;
        foreach (self::decoded($listed->body) as $held) {
            $name = is_array($held) ? ($held['name'] ?? null) : null;
            if (! is_string($name) || ! str_starts_with($name, self::PREFIX) || isset($keptNames[$name])) {
                continue;
            }
            $dropped = $this->call(HttpMethod::Delete, '/collections/'.rawurlencode($name), null, self::CALL_SECONDS);
            if ($dropped instanceof Refusal) {
                return $dropped;
            }
            if ($dropped->succeeded()) {
                $removed++;
            } elseif ($dropped->status !== 404) {
                return self::unavailable($dropped, 'drop a collection');
            }
        }

        return $removed;
    }

    /**
     * The collection's name at the engine.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    public static function name(SearchCollection $collection): string
    {
        return self::PREFIX.$collection->name;
    }

    /**
     * The schema a collection is made with: each declared field, optional, indexed, of the engine's type
     * for it, and the digest of the declaration in its metadata.
     *
     * @param  SearchCollection  $collection  The collection.
     * @return array<string, mixed>
     */
    public static function schema(SearchCollection $collection): array
    {
        return [
            'name' => self::name($collection),
            'fields' => array_map(static fn (SearchField $field): array => [
                'name' => $field->name,
                'type' => match ($field->type) {
                    SearchFieldType::Text => 'string',
                    SearchFieldType::TextList => 'string[]',
                    SearchFieldType::Integer => 'int64',
                    SearchFieldType::Boolean => 'bool',
                },
                'optional' => true,
                'index' => true,
                'facet' => false,
            ], array_values($collection->fields)),
            'metadata' => [self::FIELDS_METADATA => $collection->fieldsDigest()],
        ];
    }

    /**
     * One ask as a search of the multi-search, with the minus taken off the front of each word; found
     * empty for words that hold no letter or digit; a refusal for conditions that cannot be written safely.
     *
     * @param  SearchQuery  $ask  The ask.
     * @return array<string, string|int|bool>|SearchFound|Refusal
     */
    private static function searchOne(SearchQuery $ask): array|SearchFound|Refusal
    {
        $words = self::withoutExclusions($ask->words);
        if (preg_match('/[\p{L}\p{N}]/u', $words) !== 1) {
            return new SearchFound([], false);
        }
        $filter = TypesenseFilter::of($ask->conditions);
        if ($filter === null) {
            return self::askFailed('A condition holds a text with a backtick or a backslash, which the engine\'s filter cannot hold.');
        }
        $fields = [];
        $weights = [];
        $typos = [];
        foreach ($ask->weights as $weight) {
            $fields[] = $weight->field;
            $weights[] = (string) $weight->weight;
            $typos[] = $ask->collection->field($weight->field)?->forgivesTypos === true ? (string) self::TYPOS_FORGIVEN : '0';
        }
        $search = [
            'collection' => self::name($ask->collection),
            'q' => $words,
            'query_by' => implode(',', $fields),
            'query_by_weights' => implode(',', $weights),
            'num_typos' => implode(',', $typos),
            'prefix' => implode(',', array_fill(0, count($fields), 'true')),
            'drop_tokens_threshold' => 0,
            'include_fields' => 'id',
            'highlight_fields' => implode(',', $fields),
            'enable_highlight_v1' => true,
            'offset' => $ask->offset,
            'limit' => $ask->limit + 1,
        ];
        if ($filter !== '') {
            $search['filter_by'] = $filter;
        }

        return $search;
    }

    /**
     * The words with the minus taken off the front of each, so no word is an exclusion: the engine reads a
     * word that begins with one as a word to leave out, and words that are all such as its ask for
     * everything.
     *
     * @param  string  $words  The words typed.
     */
    private static function withoutExclusions(string $words): string
    {
        return (string) preg_replace('/(^|\s)-+/u', '$1', $words);
    }

    /**
     * What one search found: up to the ask's limit, more where the engine gave one beyond it, and for each
     * hit its id and the words that matched in each field asked.
     *
     * @param  SearchQuery  $ask  The ask.
     * @param  array<mixed>  $result  The engine's result for it.
     */
    private static function found(SearchQuery $ask, array $result): SearchFound|Refusal
    {
        $hits = $result['hits'] ?? null;
        if (! is_array($hits) || isset($result['error'])) {
            return self::askFailed('The engine failed one search'.(is_int($result['code'] ?? null) ? ' with '.$result['code'] : '').'.');
        }
        $asked = array_map(static fn (SearchWeight $weight): string => $weight->field, $ask->weights);
        $found = [];
        $seen = [];
        foreach (array_values($hits) as $hit) {
            $id = is_array($hit) && is_array($hit['document'] ?? null) ? ($hit['document']['id'] ?? null) : null;
            if (! is_string($id) || $id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $found[] = new SearchHit($id, self::matched(is_array($hit['highlights'] ?? null) ? $hit['highlights'] : [], $asked));
        }

        return new SearchFound(array_slice($found, 0, $ask->limit), count($found) > $ask->limit);
    }

    /**
     * The words that matched in each field asked, from a hit's highlights: a field's matched words, or
     * for a list of text the matched words of each of its values.
     *
     * @param  array<mixed>  $highlights  The hit's highlights.
     * @param  list<string>  $asked  The fields asked.
     * @return array<string, list<string>>
     */
    private static function matched(array $highlights, array $asked): array
    {
        $matched = [];
        foreach ($highlights as $highlight) {
            $field = is_array($highlight) ? ($highlight['field'] ?? null) : null;
            if (! is_string($field) || ! in_array($field, $asked, true) || ! is_array($highlight['matched_tokens'] ?? null)) {
                continue;
            }
            $words = [];
            array_walk_recursive($highlight['matched_tokens'], static function (mixed $word) use (&$words): void {
                if (is_string($word) && $word !== '') {
                    $words[] = $word;
                }
            });
            if ($words !== []) {
                $matched[$field] = array_values(array_unique([...($matched[$field] ?? []), ...$words]));
            }
        }

        return $matched;
    }

    /**
     * One call to the engine; a refusal where it could not be made or gave no whole answer. While the
     * engine does not answer, the circuit breaker answers in its place, at once, and no call is made; a
     * call left without a whole answer is counted to it, and one answered clears the count.
     *
     * @param  HttpMethod  $method  The method.
     * @param  string  $path  The path, with its query.
     * @param  ?string  $body  The body; null for none.
     * @param  int  $seconds  The time it may take.
     * @param  bool  $withKey  Whether it carries the key.
     * @param  string  $type  The body's type.
     * @return OwnServiceResponse|Refusal A refusal with code `addressRefused` or `unavailable`.
     */
    private function call(HttpMethod $method, string $path, ?string $body, int $seconds, bool $withKey = true, string $type = 'application/json'): OwnServiceResponse|Refusal
    {
        $headers = $withKey ? ['X-TYPESENSE-API-KEY' => $this->configuration->key] : [];
        if ($body !== null) {
            $headers['Content-Type'] = $type;
        }
        if (! $this->breaker->allows()) {
            return self::paused();
        }
        $response = $this->http->send($method, $this->configuration->url().$path, $headers, $body, $seconds);
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response->status === null) {
            $this->breaker->failed();

            return self::notReached();
        }
        $this->breaker->answered();

        return $response;
    }

    /**
     * A value as JSON.
     *
     * @param  array<mixed>  $value  The value.
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A body decoded as a JSON object; empty where it is not one.
     *
     * @param  string  $body  The body.
     * @return array<mixed>
     */
    private static function decoded(string $body): array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The lines of a body of JSON lines, each decoded; a line that is not an object is an empty one.
     *
     * @param  string  $body  The body.
     * @return list<array<mixed>>
     */
    private static function lines(string $body): array
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (trim($line) !== '') {
                $lines[] = self::decoded($line);
            }
        }

        return $lines;
    }

    /**
     * The refusal of an engine that does not answer as it should.
     *
     * @param  string  $why  Why, in words for an admin.
     */
    private static function notAnswering(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The search engine does not answer as it should.');
    }

    /**
     * The refusal of a call not made, since the engine has not answered the calls before it.
     */
    private static function paused(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Search is not working right now.', 'The search engine did not answer the calls before this one, so search pauses before asking it again.');
    }

    /**
     * The refusal of a call the engine did not answer.
     */
    private static function notReached(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Search is not working right now.', 'The search engine could not be reached in time.');
    }

    /**
     * The refusal of a call the engine answered with an error.
     *
     * @param  OwnServiceResponse  $response  Its answer.
     * @param  string  $what  What was asked, for the developer.
     */
    private static function unavailable(OwnServiceResponse $response, string $what): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            $response->status === 503 ? 'The search engine is starting up. Try again in a minute.' : 'Search is not working right now.',
            "The engine answered {$response->status} when asked to {$what}.",
        );
    }

    /**
     * The refusal of one ask, in its place.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function askFailed(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'That search could not be answered.', $why);
    }

    /**
     * The refusal of a collection that is not fitted.
     */
    private static function notFitted(): Refusal
    {
        return new Refusal(RefusalCode::NotFound, 'That search collection is not set up.', 'The engine holds no collection of that name.');
    }
}
