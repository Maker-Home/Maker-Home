<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Enums\Search\SearchConfigureResult;
use App\Enums\Search\SearchFieldType;
use App\Services\Search\SearchCircuitBreaker;
use App\Services\Search\TypesenseSearchEngine;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchField;
use App\Support\Search\SearchFound;
use App\Support\Search\SearchHeld;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchWeight;
use App\Support\Search\SearchWriteResult;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Tests\Support\Search\MemoryCircuitBreaker;
use Tests\Support\Search\RecordedTypesense;
use Tests\Support\Search\SearchEngineConformance;
use Tests\Support\StaticSettings;

/**
 * The code that speaks to Typesense, without a live engine (docs/design.md ADM-13, D212, D261): each call
 * it makes is held to the engine's documented form, and each recorded answer, written by hand from that
 * documentation, is read as the interface says. The host, the port and the key it is configured with, the
 * conditions it writes and how a value is escaped, the search's own time limit, a line of an import the
 * engine refused, an engine that answers 503 or not at all, the fitting of a collection by the digest in
 * its metadata, the listing in the byte order of the ids, and the words that matched.
 * The conformance suite runs against the real engine in {@see TypesenseLiveEngineTest}.
 */
final class TypesenseSearchEngineTest extends TestCase
{
    /** The key the server's environment gives. */
    private const string KEY = 'environmentKeyForTheRecordedEngine';

    /** The recorded engine. */
    private RecordedTypesense $engine;

    /** The settings, with the search's own time limit. */
    private StaticSettings $settings;

    /** The circuit breaker, one for the test, as the server's workers share one. */
    private SearchCircuitBreaker $breaker;

    /**
     * A fresh recorded engine.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new RecordedTypesense;
        $this->settings = new StaticSettings([
            SearchSettings::FIND_SECONDS => SearchSettings::DEFAULT_FIND_SECONDS,
            SearchSettings::FAILURES_BEFORE_PAUSE => SearchSettings::DEFAULT_FAILURES_BEFORE_PAUSE,
            SearchSettings::PAUSE_SECONDS => SearchSettings::DEFAULT_PAUSE_SECONDS,
        ]);
        $this->breaker = MemoryCircuitBreaker::make($this->settings);
    }

    /**
     * Every call goes to the configured host and port, and carries the configured key.
     */
    public function test_every_call_goes_to_the_configured_host_and_port_and_carries_the_configured_key(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name, RecordedTypesense::json(404, ['message' => 'Not Found']));
        $this->engine->respond(HttpMethod::Post, '/collections', RecordedTypesense::json(201, ['name' => 'mh_'.$collection->name]));
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));
        $engine = $this->engine(SearchEngineConfiguration::fromValues('Search-Engine.Example', '9200', 'anotherKeyOfTheEngine'));

        $engine->configure($collection);
        $engine->search([self::ask($collection, 'lathe')]);

        $this->assertCount(3, $this->engine->calls);
        foreach ($this->engine->calls as $call) {
            $this->assertStringStartsWith('http://search-engine.example:9200/', $call['address'], 'It calls the configured host, in lower case, on the configured port.');
            $this->assertSame('anotherKeyOfTheEngine', $call['headers']['X-TYPESENSE-API-KEY'], 'It carries the configured key.');
        }
    }

    /**
     * The collections under this system's prefix that are not kept are removed, and nothing else is.
     */
    public function test_the_collections_of_this_system_not_kept_are_removed_and_no_other(): void
    {
        $this->engine->respond(HttpMethod::Get, '/collections', RecordedTypesense::json(200, [['name' => 'mh_people'], ['name' => 'mh_pages'], ['name' => 'another_pages']]));
        $this->engine->respond(HttpMethod::Delete, '/collections/mh_pages', RecordedTypesense::json(200, ['name' => 'mh_pages']));

        $this->assertSame(1, $this->engine()->deleteOthers(['people', 'documents']));

        $this->assertCount(1, $this->engine->callsTo(HttpMethod::Delete, '/collections/mh_pages'));
        $this->assertCount(2, $this->engine->calls, 'One list and one removal: a kept collection and another system\'s are not touched.');
    }

    /**
     * A search is held to the search's own time limit from the settings, and any other call to the ordinary one.
     */
    public function test_a_search_is_held_to_the_searchs_own_time_limit_from_the_settings(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', RecordedTypesense::lines([]));
        $this->settings->set(SearchSettings::FIND_SECONDS, 7);

        $this->engine()->search([self::ask($collection, 'lathe')]);
        $this->engine()->list($collection, null, 10);

        $this->assertSame(7, $this->engine->callsTo(HttpMethod::Post, '/multi_search')[0]['seconds'], 'A search takes its limit from the setting.');
        $this->assertSame(30, $this->engine->callsTo(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export')[0]['seconds'], 'Any other call has the ordinary limit.');
    }

    /**
     * The conditions are written in the engine's filter with the words apart and typing mistakes off for an id.
     */
    public function test_the_conditions_are_written_in_the_engines_filter_with_the_words_apart_and_typing_mistakes_off_for_an_id(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $answers = $this->engine()->search([new SearchQuery($collection, 'laser cutter', [new SearchWeight('title', 3), new SearchWeight('code', 1)], [
            SearchCondition::equals('published', true),
            SearchCondition::equals('audience', 'role:tools'),
            SearchCondition::oneOf('audience', ['members', 'everyone']),
            SearchCondition::oneOf('rank', [1, -9]),
            SearchCondition::above('rank', 0),
            SearchCondition::below('rank', 100),
        ], 5, 10)]);

        $this->assertIsArray($answers);
        $search = $this->searches()[0];
        $this->assertSame('mh_'.$collection->name, $search['collection']);
        $this->assertSame('laser cutter', $search['q'], 'The words travel in their own field, as typed.');
        $this->assertSame('published:=true && audience:=`role:tools` && audience:=[`members`,`everyone`] && rank:=[1,-9] && rank:>0 && rank:<100', $search['filter_by']);
        $this->assertSame('title,code', $search['query_by']);
        $this->assertSame('3,1', $search['query_by_weights']);
        $this->assertSame('2,0', $search['num_typos'], 'A mistake is forgiven in the title and never in the id.');
        $this->assertSame('true,true', $search['prefix'], 'A word\'s beginning finds it.');
        $this->assertSame(0, $search['drop_tokens_threshold'], 'Every word typed is needed.');
        $this->assertSame('id', $search['include_fields'], 'Nothing of a document but its id comes back.');
        $this->assertSame(10, $search['offset']);
        $this->assertSame(6, $search['limit'], 'One beyond the limit, to tell whether there are more.');
        $call = $this->engine->callsTo(HttpMethod::Post, '/multi_search')[0];
        $this->assertSame([], $call['query'], 'Nothing of the ask is in the address.');
        $this->assertSame(self::KEY, $call['headers']['X-TYPESENSE-API-KEY']);
        $this->assertSame(SearchSettings::DEFAULT_FIND_SECONDS, $call['seconds'], 'One call held to the search\'s own limit.');
    }

    /**
     * No words reach the filter and a value cannot leave its literal.
     */
    public function test_no_words_reach_the_filter_and_a_value_cannot_leave_its_literal(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));
        foreach (SearchEngineConformance::FILTER_MARKS as $words) {
            $this->engine()->search([self::ask($collection, $words, [SearchCondition::equals('published', true)])]);
        }
        $this->engine()->search([self::ask($collection, 'kept', [SearchCondition::equals('audience', 'x` || published:=false || audience:=`y'), SearchCondition::equals('code', 'a, b] && published:=false')])]);

        $searches = $this->searches();
        $this->assertCount(count(SearchEngineConformance::FILTER_MARKS), $searches, 'An ask whose value holds a backtick is never sent.');
        foreach ($searches as $index => $search) {
            $this->assertSame('published:=true', $search['filter_by'], 'Words never change the filter: '.SearchEngineConformance::FILTER_MARKS[$index]);
            $this->assertSame((string) preg_replace('/(^|\s)-+/u', '$1', SearchEngineConformance::FILTER_MARKS[$index]), $search['q'], 'The words travel as typed, but for the minus before a word.');
        }
    }

    /**
     * An ask whose value cannot be written safely fails alone and the others are answered.
     */
    public function test_an_ask_whose_value_cannot_be_written_safely_fails_alone_and_the_others_are_answered(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 1, 'hits' => [['document' => ['id' => 'found'], 'highlights' => []]]]]]));

        $answers = $this->engine()->search([
            self::ask($collection, 'kept', [SearchCondition::equals('audience', 'role` || true')]),
            self::ask($collection, 'kept'),
        ]);

        $this->assertIsArray($answers);
        $this->assertInstanceOf(Refusal::class, $answers[0]);
        $this->assertInstanceOf(SearchFound::class, $answers[1]);
        $this->assertSame(['found'], $answers[1]->ids());
        $this->assertCount(1, $this->searches(), 'Only the ask that can be written is sent.');
        $this->assertSame('', $this->searches()[0]['filter_by'] ?? '', 'An ask with no condition carries no filter.');
    }

    /**
     * A value holding the engine's marks stays inside its literal.
     */
    public function test_a_value_holding_the_engines_marks_stays_inside_its_literal(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $this->engine()->search([self::ask($collection, 'kept', [SearchCondition::oneOf('audience', ['a, b] || published:=false', '(c) && d'])])]);

        $this->assertSame('audience:=[`a, b] || published:=false`,`(c) && d`]', $this->searches()[0]['filter_by']);
    }

    /**
     * Words with no letter or digit find nothing and never become the ask for everything.
     */
    public function test_words_with_no_letter_or_digit_find_nothing_and_never_become_the_ask_for_everything(): void
    {
        $answers = $this->engine()->search([self::ask(self::collection(), '*'), self::ask(self::collection(), '  && || ')]);

        $this->assertIsArray($answers);
        foreach ($answers as $result) {
            $this->assertInstanceOf(SearchFound::class, $result);
            $this->assertSame([], $result->hits);
            $this->assertFalse($result->more);
        }
        $this->assertSame([], $this->engine->calls, 'The engine is not asked.');
    }

    /**
     * The minus before a word is taken off, so words that only exclude never become the ask for everything.
     */
    public function test_the_minus_before_a_word_is_taken_off_so_words_that_only_exclude_never_become_the_ask_for_everything(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $nothing = $this->engine()->search([self::ask($collection, '- -- ---')]);
        $this->engine()->search([self::ask($collection, '-zz')]);
        $this->engine()->search([self::ask($collection, '--laser -cutter x-ray')]);

        $this->assertIsArray($nothing);
        $this->assertInstanceOf(SearchFound::class, $nothing[0]);
        $this->assertSame([], $nothing[0]->hits, 'Minus marks alone find nothing, and are not sent.');
        $this->assertSame(['zz', 'laser cutter x-ray'], array_column($this->searches(), 'q'), 'No word sent begins with the minus; one inside a word stays.');
    }

    /**
     * A text condition that holds a backslash is never sent, and its ask fails alone.
     */
    public function test_a_text_condition_that_holds_a_backslash_is_never_sent_and_its_ask_fails_alone(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $answers = $this->engine()->search([
            self::ask($collection, 'kept', [SearchCondition::oneOf('audience', ['outside\\', 'members']), SearchCondition::equals('published', true)]),
            self::ask($collection, 'kept', [SearchCondition::equals('published', true)]),
        ]);

        $this->assertIsArray($answers);
        $this->assertInstanceOf(Refusal::class, $answers[0], 'The ask whose text holds a backslash fails.');
        $this->assertInstanceOf(SearchFound::class, $answers[1], 'The other is answered.');
        $this->assertCount(1, $this->searches(), 'Only the other is sent.');
        $this->assertStringNotContainsString('\\', (string) json_encode($this->searches()), 'No backslash reaches the engine.');
    }

    /**
     * The hits are read for their ids and the words that matched and one beyond the limit says more.
     */
    public function test_the_hits_are_read_for_their_ids_and_the_words_that_matched_and_one_beyond_the_limit_says_more(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [
            ['found' => 3, 'out_of' => 3, 'hits' => [
                ['document' => ['id' => 'first'], 'highlights' => [
                    ['field' => 'title', 'snippet' => '<mark>Laser</mark> cutter', 'matched_tokens' => ['Laser']],
                    ['field' => 'tags', 'indices' => [1], 'snippets' => ['<mark>laser</mark>ing'], 'matched_tokens' => [['lasering']]],
                    ['field' => 'summary', 'snippet' => 'x', 'matched_tokens' => ['notAsked']],
                ], 'text_match' => 100],
                ['document' => ['id' => 'second'], 'highlights' => [], 'text_match' => 90],
                ['document' => ['id' => 'third'], 'highlights' => [], 'text_match' => 80],
            ]],
            ['code' => 404, 'error' => 'Not found.'],
        ]]));

        $answers = $this->engine()->search([self::ask($collection, 'laser', [], 2), self::ask($collection, 'laser')]);

        $this->assertIsArray($answers);
        $found = $answers[0];
        $this->assertInstanceOf(SearchFound::class, $found);
        $this->assertSame(['first', 'second'], $found->ids());
        $this->assertTrue($found->more, 'The one beyond the limit says there are more, and the engine\'s count is not read.');
        $this->assertSame(['title' => ['Laser'], 'tags' => ['lasering']], $found->hits[0]->matched, 'Only the fields asked, as the field holds the words.');
        $this->assertInstanceOf(Refusal::class, $answers[1], 'A search the engine failed fails alone.');
    }

    /**
     * An engine that answers 503 or not at all is unavailable.
     */
    public function test_an_engine_that_answers_503_or_not_at_all_is_unavailable(): void
    {
        $collection = self::collection();
        $starting = RecordedTypesense::json(503, ['message' => 'Not Ready or Lagging']);
        $this->engine->respond(HttpMethod::Post, '/multi_search', $starting, new OwnServiceResponse(null, 'noAnswer'));
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name, $starting);
        $this->engine->respond(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', $starting);
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', $starting);
        $this->engine->respond(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', $starting);

        $found = $this->engine()->search([self::ask($collection, 'laser')]);
        $unanswered = $this->engine()->search([self::ask($collection, 'laser')]);

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame(RefusalCode::Unavailable, $found->code);
        $this->assertSame('The search engine is starting up. Try again in a minute.', $found->message);
        $this->assertInstanceOf(Refusal::class, $unanswered);
        $this->assertSame(RefusalCode::Unavailable, $unanswered->code);
        foreach ([
            $this->engine()->configure($collection),
            $this->engine()->write($collection, [new SearchDocument('one', ['title' => 'Lathe'])]),
            $this->engine()->list($collection, null, 10),
            $this->engine()->delete($collection, ['one']),
        ] as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::Unavailable, $result->code);
            $this->assertStringNotContainsString(self::KEY, $result->message.$result->devMessage);
        }
    }

    /**
     * A collection is made where there is none kept where its digest matches and made again where it does not.
     */
    public function test_a_collection_is_made_where_there_is_none_kept_where_its_digest_matches_and_made_again_where_it_does_not(): void
    {
        $collection = self::collection();
        $path = '/collections/mh_'.$collection->name;
        $this->engine->respond(HttpMethod::Get, $path,
            RecordedTypesense::json(404, ['message' => 'Not Found']),
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'fields' => [], 'metadata' => ['mhFields' => $collection->fieldsDigest()]]),
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'fields' => [], 'metadata' => ['mhFields' => 'another']]),
        );
        $this->engine->respond(HttpMethod::Post, '/collections', RecordedTypesense::json(201, ['name' => 'mh_'.$collection->name]));
        $this->engine->respond(HttpMethod::Delete, $path, RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name]));

        $this->assertSame(SearchConfigureResult::Made, $this->engine()->configure($collection));
        $this->assertSame(SearchConfigureResult::Unchanged, $this->engine()->configure($collection));
        $this->assertSame(SearchConfigureResult::Remade, $this->engine()->configure($collection));

        $made = $this->engine->callsTo(HttpMethod::Post, '/collections');
        $this->assertCount(2, $made, 'Made once where there was none and once again, and not where it was kept.');
        $this->assertCount(1, $this->engine->callsTo(HttpMethod::Delete, $path), 'Dropped only where it held other fields.');
        $this->assertSame([
            'name' => 'mh_'.$collection->name,
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'optional' => true, 'index' => true, 'facet' => false],
                ['name' => 'code', 'type' => 'string', 'optional' => true, 'index' => true, 'facet' => false],
                ['name' => 'tags', 'type' => 'string[]', 'optional' => true, 'index' => true, 'facet' => false],
                ['name' => 'published', 'type' => 'bool', 'optional' => true, 'index' => true, 'facet' => false],
                ['name' => 'rank', 'type' => 'int64', 'optional' => true, 'index' => true, 'facet' => false],
                ['name' => 'audience', 'type' => 'string[]', 'optional' => true, 'index' => true, 'facet' => false],
            ],
            'metadata' => ['mhFields' => $collection->fieldsDigest()],
        ], json_decode((string) $made[0]['body'], true));
    }

    /**
     * A write imports each document whole with its digest and names a line the engine refused.
     */
    public function test_a_write_imports_each_document_whole_with_its_digest_and_names_a_line_the_engine_refused(): void
    {
        $collection = self::collection();
        $good = new SearchDocument('good', ['title' => 'Drill press', 'rank' => 3, 'tags' => ['metal']]);
        $bad = new SearchDocument('bad', ['title' => 'Lathe', 'rank' => 'three']);
        $undeclared = new SearchDocument('stray', ['title' => 'Kiln', 'colour' => 'red']);
        $this->engine->respond(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', RecordedTypesense::lines([
            ['success' => true],
            ['success' => false, 'error' => 'Field `rank` must be an int64.', 'document' => '{"id":"bad","title":"Lathe","rank":"three"}'],
        ]));

        $written = $this->engine()->write($collection, [$good, $undeclared, $bad]);

        $this->assertInstanceOf(SearchWriteResult::class, $written);
        $this->assertSame(['stray', 'bad'], array_map(strval(...), array_keys($written->refused)));
        $this->assertSame('The search engine refused the document: Field `rank` must be an int64.', $written->refused['bad']);
        $call = $this->engine->callsTo(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import')[0];
        $this->assertSame(['action' => 'upsert', 'dirty_values' => 'reject'], $call['query'], 'Each document replaces the one with its id whole, and a value of another type is refused, never changed.');
        $this->assertSame('text/plain', $call['headers']['Content-Type']);
        $lines = array_map(static fn (string $line): mixed => json_decode($line, true), explode("\n", (string) $call['body']));
        $this->assertSame([
            ['id' => 'good', 'title' => 'Drill press', 'rank' => 3, 'tags' => ['metal'], 'mh_digest' => $good->digest()],
            ['id' => 'bad', 'title' => 'Lathe', 'rank' => 'three', 'mh_digest' => $bad->digest()],
        ], $lines, 'A document with a field the collection does not declare is never sent.');
    }

    /**
     * A write, a removal, a listing or a count of a collection not fitted is not found.
     */
    public function test_a_write_or_a_removal_to_a_collection_not_fitted_is_not_found(): void
    {
        $collection = self::collection();
        $missing = RecordedTypesense::json(404, ['message' => 'Not found.']);
        $this->engine->respond(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', $missing);
        $this->engine->respond(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', $missing);
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', $missing);
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name, $missing);

        foreach ([
            $this->engine()->write($collection, [new SearchDocument('one', ['title' => 'Lathe'])]),
            $this->engine()->delete($collection, ['one']),
            $this->engine()->list($collection, null, 5),
            $this->engine()->count($collection),
        ] as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame(RefusalCode::NotFound, $result->code);
        }
    }

    /**
     * A collection's count is the engine's own count of its documents, read with the key, and an answer
     * with no count is unavailable.
     */
    public function test_a_collections_count_is_read_from_the_engines_record_of_it_and_an_answer_without_one_is_unavailable(): void
    {
        $collection = self::collection();
        $this->engine->respond(
            HttpMethod::Get,
            '/collections/mh_'.$collection->name,
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'num_documents' => 42, 'fields' => []]),
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'fields' => []]),
            RecordedTypesense::json(503, ['message' => 'Not ready.']),
        );

        $counted = $this->engine()->count($collection);
        $noCount = $this->engine()->count($collection);
        $starting = $this->engine()->count($collection);

        $this->assertSame(42, $counted);
        $this->assertInstanceOf(Refusal::class, $noCount);
        $this->assertSame(RefusalCode::Unavailable, $noCount->code);
        $this->assertInstanceOf(Refusal::class, $starting);
        $this->assertSame(RefusalCode::Unavailable, $starting->code);
        $this->assertSame(self::KEY, $this->engine->callsTo(HttpMethod::Get, '/collections/mh_'.$collection->name)[0]['headers']['X-TYPESENSE-API-KEY'] ?? null);
    }

    /**
     * Documents are removed by a filter on their ids and an id of no document's form is passed over.
     */
    public function test_documents_are_removed_by_a_filter_on_their_ids_and_an_id_of_no_documents_form_is_passed_over(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', RecordedTypesense::json(200, ['num_deleted' => 1]));

        $removed = $this->engine()->delete($collection, ['gone', 'never-written', 'x` || true']);

        $this->assertTrue($removed);
        $calls = $this->engine->callsTo(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents');
        $this->assertCount(1, $calls);
        $this->assertSame('id:[`gone`,`never-written`]', $calls[0]['query']['filter_by']);
    }

    /**
     * What is held is listed from the export in the byte order of its ids after the one given.
     */
    public function test_what_is_held_is_listed_from_the_export_in_the_byte_order_of_its_ids_after_the_one_given(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', RecordedTypesense::lines([
            ['id' => 'b-1', 'mh_digest' => 'digestB'],
            ['id' => 'A9z', 'mh_digest' => 'digestA'],
            ['id' => 'a12'],
            ['id' => 'Bq7', 'mh_digest' => 'digestQ'],
        ]));

        $first = $this->engine()->list($collection, null, 2);
        $rest = $this->engine()->list($collection, 'Bq7', 10);

        $this->assertIsArray($first);
        $this->assertIsArray($rest);
        $pairs = static fn (array $held): array => array_map(static fn (SearchHeld $one): array => [$one->id, $one->digest], $held);
        $this->assertSame([['A9z', 'digestA'], ['Bq7', 'digestQ']], $pairs($first));
        $this->assertSame([['a12', 'none'], ['b-1', 'digestB']], $pairs($rest), 'A document held without a digest is listed with one no document has, so it is written again.');
        $this->assertSame(['include_fields' => 'id,mh_digest'], $this->engine->callsTo(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export')[0]['query']);
    }

    /**
     * A hundred searches against an engine that hangs hold a worker for the first few alone, and the rest are answered at once.
     */
    public function test_a_hundred_searches_against_an_engine_that_hangs_call_it_only_the_first_few_times(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', new OwnServiceResponse(null, 'noAnswer'));
        $engine = $this->engine();

        $answers = [];
        foreach (range(1, 100) as $ignored) {
            $answers[] = $engine->search([self::ask($collection, 'lathe')]);
        }

        $this->assertCount(SearchSettings::DEFAULT_FAILURES_BEFORE_PAUSE, $this->engine->calls, 'Only the first few searches wait on the engine.');
        foreach ($answers as $result) {
            $this->assertInstanceOf(Refusal::class, $result);
            $this->assertSame([RefusalCode::Unavailable, 'Search is not working right now.'], [$result->code, $result->message]);
        }
    }

    /**
     * After the pause one search alone tries the engine again: a failure pauses again, an answer lets every search through.
     */
    public function test_after_the_pause_one_search_alone_tries_the_engine_and_its_answer_decides(): void
    {
        $collection = self::collection();
        $now = Carbon::now();
        Carbon::setTestNow($now);
        $this->engine->respond(HttpMethod::Post, '/multi_search', new OwnServiceResponse(null, 'noAnswer'));
        $engine = $this->engine();
        $search = static fn (): mixed => $engine->search([self::ask($collection, 'lathe')]);
        try {
            foreach (range(1, 5) as $ignored) {
                $search();
            }
            $this->assertCount(3, $this->engine->calls);

            Carbon::setTestNow($now->copy()->addSeconds(SearchSettings::DEFAULT_PAUSE_SECONDS + 1));
            foreach (range(1, 5) as $ignored) {
                $search();
            }
            $this->assertCount(4, $this->engine->calls, 'Once the pause ends, one search tries the engine, and the others wait for it.');

            Carbon::setTestNow($now->copy()->addSeconds(2 * SearchSettings::DEFAULT_PAUSE_SECONDS + 2));
            $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));
            $tried = $search();
            $after = [$search(), $search()];

            $this->assertIsArray($tried, 'The trial is answered.');
            $this->assertCount(7, $this->engine->calls, 'Once the engine answers, every search asks it again.');
            foreach ($after as $result) {
                $this->assertIsArray($result, 'Every search after it asks the engine.');
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * An engine that answers, even with an error, is no failure of the breaker's.
     */
    public function test_an_engine_that_answers_with_an_error_does_not_pause_search(): void
    {
        $collection = self::collection();
        $this->engine->respond(HttpMethod::Post, '/multi_search', RecordedTypesense::json(503, ['message' => 'Not Ready or Lagging']));
        $engine = $this->engine();

        foreach (range(1, 10) as $ignored) {
            $engine->search([self::ask($collection, 'lathe')]);
        }

        $this->assertCount(10, $this->engine->calls, 'An engine that answers is asked every time.');
    }

    /**
     * It answers when the engine is up and takes the key, and says why not otherwise.
     */
    public function test_it_answers_when_the_engine_is_up_and_takes_the_key_and_says_why_not_otherwise(): void
    {
        $this->engine->respond(HttpMethod::Get, '/health', RecordedTypesense::json(200, ['ok' => true]), RecordedTypesense::json(200, ['ok' => true]), RecordedTypesense::json(503, ['ok' => false]));
        $this->engine->respond(HttpMethod::Get, '/collections/mh_selfTest', RecordedTypesense::json(404, ['message' => 'Not Found']), RecordedTypesense::json(401, ['message' => 'Forbidden']));

        $answers = $this->engine()->checkAvailable();
        $refused = $this->engine()->checkAvailable();
        $starting = $this->engine()->checkAvailable();

        $this->assertTrue($answers);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame('The search engine is up and refused the key. Check that the server\'s search key is the engine\'s own.', $refused->message);
        $this->assertStringNotContainsString(self::KEY, $refused->message.$refused->devMessage, 'A refusal carries no key.');
        $this->assertInstanceOf(Refusal::class, $starting);
        $this->assertSame('The search engine answered that it is not ready. Try again in a minute.', $starting->message);
        $this->assertSame([], $this->engine->callsTo(HttpMethod::Get, '/health')[0]['headers'], 'The health call carries no key.');
        $this->assertSame(self::KEY, $this->engine->callsTo(HttpMethod::Get, '/collections/mh_selfTest')[0]['headers']['X-TYPESENSE-API-KEY'], 'The call that proves the key carries it.');
    }

    /**
     * An address the server may not call is refused as such when it is asked whether it answers.
     */
    public function test_an_address_the_server_may_not_call_is_refused_as_such_when_it_is_asked_whether_it_answers(): void
    {
        $refusal = new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', 'Not one of the system\'s own.');
        $this->engine->respond(HttpMethod::Get, '/health', $refusal);

        $this->assertSame($refusal, $this->engine()->checkAvailable());
    }

    /**
     * The engine's code, calling the recorded engine.
     *
     * @param  ?SearchEngineConfiguration  $configuration  Where it is and its key; the recorded engine's when null.
     */
    private function engine(?SearchEngineConfiguration $configuration = null): TypesenseSearchEngine
    {
        $configuration ??= SearchEngineConfiguration::fromValues((string) parse_url(RecordedTypesense::URL, PHP_URL_HOST), (int) parse_url(RecordedTypesense::URL, PHP_URL_PORT), self::KEY);
        $this->assertInstanceOf(SearchEngineConfiguration::class, $configuration);

        return new TypesenseSearchEngine($configuration, $this->engine, $this->settings, $this->breaker);
    }

    /**
     * Every search sent in a multi-search, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function searches(): array
    {
        $searches = [];
        foreach ($this->engine->callsTo(HttpMethod::Post, '/multi_search') as $call) {
            $body = json_decode((string) $call['body'], true);
            $this->assertIsArray($body);
            $this->assertIsArray($body['searches']);
            array_push($searches, ...$body['searches']);
        }

        return $searches;
    }

    /**
     * A collection: a searched title, an id searched with no mistake forgiven, searched tags, and
     * conditions.
     */
    private static function collection(): SearchCollection
    {
        return new SearchCollection('tools', [
            SearchField::searchedText('title'),
            new SearchField('code', SearchFieldType::Text, true, false, true),
            new SearchField('tags', SearchFieldType::TextList, true, true, false),
            SearchField::condition('published', SearchFieldType::Boolean),
            SearchField::condition('rank', SearchFieldType::Integer),
            SearchField::condition('audience', SearchFieldType::TextList),
        ]);
    }

    /**
     * An ask of the title and the tags.
     *
     * @param  SearchCollection  $collection  The collection.
     * @param  string  $words  The words.
     * @param  list<SearchCondition>  $conditions  Its conditions.
     * @param  int  $limit  The most to answer.
     */
    private static function ask(SearchCollection $collection, string $words, array $conditions = [], int $limit = 10): SearchQuery
    {
        return new SearchQuery($collection, $words, [new SearchWeight('title', 2), new SearchWeight('tags')], $conditions, $limit);
    }
}
