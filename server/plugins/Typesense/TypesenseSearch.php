<?php

declare(strict_types=1);

namespace Plugins\Typesense;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\OwnServiceHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Enums\Integrations\SearchFieldType;
use App\Enums\Integrations\SearchFitOutcome;
use App\Support\Integrations\OwnServiceAnswer;
use App\Support\Refusal;

/**
 * Search through Typesense (docs/design.md ADM-13, D212), a search engine that runs beside the server on
 * the system's own network and is reached only through {@see OwnServiceHttp}, at the address in the
 * settings, with the key in the settings.
 *
 * A collection is kept at the engine under the name `mh_` and the core's name, so the narrow key, which
 * reaches only names that begin so, reaches nothing else the engine holds. Its fields are the declared
 * ones, each optional, and it carries the digest of the declaration in its metadata, so fitting it again
 * tells a collection that holds the declared fields from one that holds others. Every document carries
 * the digest written with it in a field the engine keeps and does not index, `mh_digest`, which no
 * declared field can be named, since a declared name holds no underscore.
 *
 * It writes with the engine's import call, replacing each document whole, with values of another type
 * than their field's refused rather than changed, and reads each line's result; it removes with a
 * filter on ids; it lists what is held with the export call, sorted here into the byte order of the ids;
 * and it finds with one multi-search, the words of each ask in the body of the call, apart from its
 * conditions ({@see TypesenseFilter}), every word needed, a word's beginning found, and typing mistakes
 * forgiven only in a field that says so, so never in an id. From a hit it takes the id and the words
 * that matched, and nothing else; it never answers the engine's count. Words that hold no letter or
 * digit find nothing, so no ask becomes the engine's ask for everything.
 *
 * A refusal or a fault carries no key and nothing a document holds.
 */
final readonly class TypesenseSearch implements SearchInterface
{
    /** The prefix of every collection this plugin keeps at the engine. */
    public const string PREFIX = 'mh_';

    /** The field every document carries its digest in. */
    public const string DIGEST_FIELD = 'mh_digest';

    /** The key in a collection's metadata that holds the digest of its declared fields. */
    public const string FIELDS_METADATA = 'mhFields';

    /** The rights of the narrow key: make, fill, search and remove collections, and nothing of keys. */
    public const array NARROW_ACTIONS = [
        'collections:create',
        'collections:delete',
        'collections:get',
        'documents:import',
        'documents:export',
        'documents:delete',
        'documents:search',
    ];

    /** The seconds one ask of the engine may take: the search's own limit. */
    private const int FIND_SECONDS = 2;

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
     * @param  PluginContext  $context  Its settings.
     * @param  OwnServiceHttp  $http  The one way to the engine.
     */
    public function __construct(
        private PluginContext $context,
        private OwnServiceHttp $http,
    ) {}

    /**
     * Ask whether the engine is up, then ask it for a collection no one makes, which proves the key: a
     * key it takes is answered that there is none, and a key it does not take is refused. Nothing is
     * changed.
     *
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` for an address that may not be
     *                                 called.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        $settings = TypesenseSettings::read($this->context->settings);
        $refused = $settings->refusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $health = $this->call($settings, HttpMethod::Get, '/health', null, self::CALL_SECONDS, false);
        if ($health instanceof Refusal) {
            return $health->code === RefusalCode::AddressRefused ? $health : new SelfTestOutcome(false, 'The search engine could not be reached at the address set.');
        }
        if (! $health->succeeded() || (self::decoded($health->body)['ok'] ?? null) !== true) {
            return new SelfTestOutcome(false, 'The search engine answered that it is not ready. Try again in a minute.');
        }
        $probe = $this->call($settings, HttpMethod::Get, '/collections/'.self::PREFIX.'selfTest', null, self::CALL_SECONDS);
        if ($probe instanceof Refusal) {
            return new SelfTestOutcome(false, 'The search engine could not be reached at the address set.');
        }
        if ($probe->status === 401 || $probe->status === 403) {
            return new SelfTestOutcome(false, 'The search engine is up and refused the key. Check the key in the settings.');
        }
        if ($probe->status !== 404 && ! $probe->succeeded()) {
            return new SelfTestOutcome(false, 'The search engine is up and could not answer. Try again in a minute.');
        }

        return new SelfTestOutcome(true, 'The search engine is up and took the key.');
    }

    /**
     * Make the collection hold exactly the declared fields.
     *
     * @param  SearchCollection  $collection  The collection.
     * @return SearchFitOutcome|Refusal A refusal with code `unavailable`.
     */
    #[\Override]
    public function fit(SearchCollection $collection): SearchFitOutcome|Refusal
    {
        $settings = $this->settings();
        if ($settings instanceof Refusal) {
            return $settings;
        }
        $path = '/collections/'.self::name($collection);
        $held = $this->call($settings, HttpMethod::Get, $path, null, self::CALL_SECONDS);
        if ($held instanceof Refusal) {
            return $held;
        }
        if ($held->succeeded()) {
            $metadata = self::decoded($held->body)['metadata'] ?? null;
            if (is_array($metadata) && ($metadata[self::FIELDS_METADATA] ?? null) === $collection->fieldsDigest()) {
                return SearchFitOutcome::Unchanged;
            }
            $dropped = $this->call($settings, HttpMethod::Delete, $path, null, self::CALL_SECONDS);
            if ($dropped instanceof Refusal) {
                return $dropped;
            }
            if (! $dropped->succeeded() && $dropped->status !== 404) {
                return self::unavailable($dropped, 'drop a collection');
            }
        } elseif ($held->status !== 404) {
            return self::unavailable($held, 'read a collection');
        }
        $made = $this->call($settings, HttpMethod::Post, '/collections', self::json(self::schema($collection)), self::CALL_SECONDS);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (! $made->succeeded()) {
            return self::unavailable($made, 'make a collection');
        }

        return $held->succeeded() ? SearchFitOutcome::Remade : SearchFitOutcome::Made;
    }

    /**
     * Write documents, each replacing the one with its id whole. A document with a field the collection
     * does not declare is refused here; one whose value the engine refuses is named with the engine's
     * reason.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  list<SearchDocument>  $documents  The documents.
     * @return SearchWritten|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function write(SearchCollection $collection, array $documents): SearchWritten|Refusal
    {
        $settings = $this->settings();
        if ($settings instanceof Refusal) {
            return $settings;
        }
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
            return new SearchWritten($refused);
        }
        $answer = $this->call($settings, HttpMethod::Post, '/collections/'.self::name($collection).'/documents/import?'.http_build_query(['action' => 'upsert', 'dirty_values' => 'reject']), implode("\n", $lines), self::CALL_SECONDS, true, 'text/plain');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->status === 404) {
            return self::notFitted();
        }
        if (! $answer->succeeded()) {
            return self::unavailable($answer, 'import documents');
        }
        $results = self::lines($answer->body);
        if (count($results) !== count($sent)) {
            return new Refusal(RefusalCode::Unavailable, 'The search engine could not take the documents now.', 'The engine answered an import with '.count($results).' lines for '.count($sent).' documents.');
        }
        foreach ($results as $index => $result) {
            if (($result['success'] ?? null) !== true) {
                $error = is_string($result['error'] ?? null) && trim($result['error']) !== '' ? trim($result['error']) : 'no reason given';
                $refused[$sent[$index]] = mb_substr('The search engine refused the document: '.$error, 0, SearchWritten::REASON_MAX_LENGTH);
            }
        }

        return new SearchWritten($refused);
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
    public function remove(SearchCollection $collection, array $ids): true|Refusal
    {
        $settings = $this->settings();
        if ($settings instanceof Refusal) {
            return $settings;
        }
        $plain = array_values(array_unique(array_filter($ids, static fn (string $id): bool => preg_match(self::ID_PATTERN, $id) === 1)));
        foreach (array_chunk($plain, self::REMOVE_BATCH) as $batch) {
            $answer = $this->call($settings, HttpMethod::Delete, '/collections/'.self::name($collection).'/documents?'.http_build_query(['filter_by' => TypesenseFilter::ids($batch), 'batch_size' => self::REMOVE_BATCH]), null, self::CALL_SECONDS);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if ($answer->status === 404) {
                return self::notFitted();
            }
            if (! $answer->succeeded()) {
                return self::unavailable($answer, 'remove documents');
            }
        }

        return true;
    }

    /**
     * What the collection holds, from the export of each document's id and digest, in the byte order of
     * the ids, a page at a time. The engine exports in an order of its own, so each page reads the
     * whole export; at the size the system's collections have that is a few megabytes at most.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<SearchHeld>|Refusal A refusal with code `notFound` or `unavailable`.
     */
    #[\Override]
    public function held(SearchCollection $collection, ?string $after, int $limit): array|Refusal
    {
        $settings = $this->settings();
        if ($settings instanceof Refusal) {
            return $settings;
        }
        $answer = $this->call($settings, HttpMethod::Get, '/collections/'.self::name($collection).'/documents/export?'.http_build_query(['include_fields' => 'id,'.self::DIGEST_FIELD]), null, self::CALL_SECONDS);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->status === 404) {
            return self::notFitted();
        }
        if (! $answer->succeeded()) {
            return self::unavailable($answer, 'export documents');
        }
        $digests = [];
        foreach (self::lines($answer->body) as $line) {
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
     * Answer the asks with one multi-search. An ask whose conditions cannot be written safely, or that
     * the engine fails, fails alone.
     *
     * @param  list<SearchAsk>  $asks  The asks.
     * @return list<SearchFound|Refusal>|Refusal A refusal with code `unavailable` in place of them all.
     */
    #[\Override]
    public function find(array $asks): array|Refusal
    {
        $settings = $this->settings();
        if ($settings instanceof Refusal) {
            return $settings;
        }
        $answers = [];
        $searches = [];
        foreach ($asks as $index => $ask) {
            $search = self::search($ask);
            if ($search instanceof Refusal || $search instanceof SearchFound) {
                $answers[$index] = $search;

                continue;
            }
            $searches[$index] = $search;
        }
        if ($searches !== []) {
            $answer = $this->call($settings, HttpMethod::Post, '/multi_search', self::json(['searches' => array_values($searches)]), self::FIND_SECONDS);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if (! $answer->succeeded()) {
                return self::unavailable($answer, 'search');
            }
            $results = self::decoded($answer->body)['results'] ?? null;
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
     * Make the narrow key with the first key: one that may make, fill, search and remove the collections
     * whose names begin with the prefix, and may not make keys.
     *
     * @param  string  $firstKey  The engine's first key.
     * @return string|Refusal A refusal with code `unavailable` or `addressRefused`.
     */
    #[\Override]
    public function narrowKey(#[\SensitiveParameter] string $firstKey): string|Refusal
    {
        $settings = TypesenseSettings::read($this->context->settings);
        if ($settings->address === null) {
            return $settings->refusal() ?? self::notReached();
        }
        $body = self::json([
            'description' => 'The member system\'s own key: its search collections alone, and no keys.',
            'actions' => self::NARROW_ACTIONS,
            'collections' => [self::PREFIX.'.*'],
        ]);
        $answer = $this->http->send(HttpMethod::Post, $settings->address.'/keys', ['X-TYPESENSE-API-KEY' => $firstKey, 'Content-Type' => 'application/json'], $body, self::CALL_SECONDS);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->status === 401 || $answer->status === 403) {
            return new Refusal(RefusalCode::Unavailable, 'The search engine refused the first key. Check it and try again.', 'The engine refused the first key when asked for a narrow key.');
        }
        $value = $answer->succeeded() ? (self::decoded($answer->body)['value'] ?? null) : null;
        if (! is_string($value) || $value === '') {
            return self::unavailable($answer, 'make a key');
        }

        return $value;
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
     * One ask as a search of the multi-search; found empty for words that hold no letter or digit; a
     * refusal for conditions that cannot be written safely.
     *
     * @param  SearchAsk  $ask  The ask.
     * @return array<string, string|int|bool>|SearchFound|Refusal
     */
    private static function search(SearchAsk $ask): array|SearchFound|Refusal
    {
        if (preg_match('/[\p{L}\p{N}]/u', $ask->words) !== 1) {
            return new SearchFound([], false);
        }
        $filter = TypesenseFilter::of($ask->conditions);
        if ($filter === null) {
            return self::askFailed('A condition holds a text with a backtick, which the engine\'s filter cannot hold.');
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
            'q' => $ask->words,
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
     * What one search found: up to the ask's limit, more where the engine gave one beyond it, and for each
     * hit its id and the words that matched in each field asked.
     *
     * @param  SearchAsk  $ask  The ask.
     * @param  array<mixed>  $result  The engine's result for it.
     */
    private static function found(SearchAsk $ask, array $result): SearchFound|Refusal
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
     * The settings, complete, or why they are not.
     */
    private function settings(): TypesenseSettings|Refusal
    {
        $settings = TypesenseSettings::read($this->context->settings);

        return $settings->refusal() ?? $settings;
    }

    /**
     * One call to the engine; a refusal where it could not be made or gave no whole answer.
     *
     * @param  TypesenseSettings  $settings  The settings, complete.
     * @param  HttpMethod  $method  The method.
     * @param  string  $path  The path, with its query.
     * @param  ?string  $body  The body; null for none.
     * @param  int  $seconds  The time it may take.
     * @param  bool  $withKey  Whether it carries the key.
     * @param  string  $type  The body's type.
     * @return OwnServiceAnswer|Refusal A refusal with code `addressRefused` or `unavailable`.
     */
    private function call(TypesenseSettings $settings, HttpMethod $method, string $path, ?string $body, int $seconds, bool $withKey = true, string $type = 'application/json'): OwnServiceAnswer|Refusal
    {
        $headers = $withKey ? ['X-TYPESENSE-API-KEY' => (string) $settings->apiKey] : [];
        if ($body !== null) {
            $headers['Content-Type'] = $type;
        }
        $answer = $this->http->send($method, $settings->address.$path, $headers, $body, $seconds);
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return $answer->status === null ? self::notReached() : $answer;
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
     * The refusal of a call the engine did not answer.
     */
    private static function notReached(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Search is not working right now.', 'The search engine could not be reached in time.');
    }

    /**
     * The refusal of a call the engine answered with an error.
     *
     * @param  OwnServiceAnswer  $answer  Its answer.
     * @param  string  $what  What was asked, for the developer.
     */
    private static function unavailable(OwnServiceAnswer $answer, string $what): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            $answer->status === 503 ? 'The search engine is starting up. Try again in a minute.' : 'Search is not working right now.',
            "The engine answered {$answer->status} when asked to {$what}.",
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
