<?php

declare(strict_types=1);

namespace Plugins\Typesense\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchCondition;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\OwnServiceHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\SearchAbility;
use App\Enums\Integrations\SearchFieldType;
use App\Enums\Integrations\SearchFitOutcome;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\OwnServiceAnswer;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\Typesense\TypesenseSearch;
use Tests\Support\Integrations\Conformance\SearchInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The Typesense plugin without a live engine (docs/design.md ADM-13, D212): each call it makes is held to
 * the engine's documented form, and each recorded answer, written by hand from that documentation, is
 * read as the contract says. The conditions it writes and how a value is escaped, a line of an import
 * the engine refused, an engine that answers 503 or not at all, the fitting of a collection by the digest
 * in its metadata, the listing in the byte order of the ids, the words that matched, and the narrow key.
 * The conformance suite runs against the real engine in {@see TypesenseEngineTest}.
 */
final class TypesenseSearchTest extends TestCase
{
    /** The key in the settings. */
    private const string KEY = 'settingsKeyForTheRecordedEngine';

    /** The recorded engine. */
    private RecordedTypesense $engine;

    /**
     * A fresh recorded engine.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new RecordedTypesense;
    }

    /**
     * The manifest names this class its three abilities its two settings and no way out.
     */
    public function test_the_manifest_names_this_class_its_three_abilities_its_two_settings_and_no_way_out(): void
    {
        $manifest = self::manifest();

        $this->assertSame(TypesenseSearch::class, $manifest->class);
        foreach (SearchAbility::cases() as $ability) {
            $this->assertTrue($manifest->declares($ability), $ability->value);
        }
        $this->assertSame(PluginSettingType::OwnServiceAddress, $manifest->setting('address')?->type);
        $this->assertFalse($manifest->setting('address')->secret);
        $this->assertTrue($manifest->setting('address')->needed);
        $this->assertTrue($manifest->setting('apiKey')?->secret);
        $this->assertTrue($manifest->setting('apiKey')->needed);
        $this->assertTrue($manifest->local);
        $this->assertSame([OwnServiceHttp::class], $manifest->services);
        $this->assertFalse(PluginFolders::reachesOutside($manifest), 'It names no way out, so it runs on a developer\'s machine.');
        $this->assertNull(PluginFolders::unfit($manifest), 'It fits the contract this server has.');
        $this->assertStringContainsString(TypesenseSearch::PREFIX, (string) $manifest->leastAuthority);
    }

    /**
     * The conditions are written in the engine's filter with the words apart and typing mistakes off for an id.
     */
    public function test_the_conditions_are_written_in_the_engines_filter_with_the_words_apart_and_typing_mistakes_off_for_an_id(): void
    {
        $collection = self::collection();
        $this->engine->answer(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $answers = $this->plugin()->find([new SearchAsk($collection, 'laser cutter', [new SearchWeight('title', 3), new SearchWeight('code', 1)], [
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
        $this->assertSame(2, $call['seconds'], 'One call held to the search\'s two seconds.');
    }

    /**
     * No words reach the filter and a value cannot leave its literal.
     */
    public function test_no_words_reach_the_filter_and_a_value_cannot_leave_its_literal(): void
    {
        $collection = self::collection();
        $this->engine->answer(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));
        foreach (SearchInterfaceConformance::FILTER_MARKS as $words) {
            $this->plugin()->find([self::ask($collection, $words, [SearchCondition::equals('published', true)])]);
        }
        $this->plugin()->find([self::ask($collection, 'kept', [SearchCondition::equals('audience', 'x` || published:=false || audience:=`y'), SearchCondition::equals('code', 'a, b] && published:=false')])]);

        $searches = $this->searches();
        $this->assertCount(count(SearchInterfaceConformance::FILTER_MARKS), $searches, 'An ask whose value holds a backtick is never sent.');
        foreach ($searches as $index => $search) {
            $this->assertSame('published:=true', $search['filter_by'], 'Words never change the filter: '.SearchInterfaceConformance::FILTER_MARKS[$index]);
            $this->assertSame(SearchInterfaceConformance::FILTER_MARKS[$index], $search['q']);
        }
    }

    /**
     * An ask whose value cannot be written safely fails alone and the others are answered.
     */
    public function test_an_ask_whose_value_cannot_be_written_safely_fails_alone_and_the_others_are_answered(): void
    {
        $collection = self::collection();
        $this->engine->answer(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 1, 'hits' => [['document' => ['id' => 'found'], 'highlights' => []]]]]]));

        $answers = $this->plugin()->find([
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
        $this->engine->answer(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [['found' => 0, 'hits' => []]]]));

        $this->plugin()->find([self::ask($collection, 'kept', [SearchCondition::oneOf('audience', ['a, b] || published:=false', '(c) && d'])])]);

        $this->assertSame('audience:=[`a, b] || published:=false`,`(c) && d`]', $this->searches()[0]['filter_by']);
    }

    /**
     * Words with no letter or digit find nothing and never become the ask for everything.
     */
    public function test_words_with_no_letter_or_digit_find_nothing_and_never_become_the_ask_for_everything(): void
    {
        $answers = $this->plugin()->find([self::ask(self::collection(), '*'), self::ask(self::collection(), '  && || ')]);

        $this->assertIsArray($answers);
        foreach ($answers as $answer) {
            $this->assertInstanceOf(SearchFound::class, $answer);
            $this->assertSame([], $answer->hits);
            $this->assertFalse($answer->more);
        }
        $this->assertSame([], $this->engine->calls, 'The engine is not asked.');
    }

    /**
     * The hits are read for their ids and the words that matched and one beyond the limit says more.
     */
    public function test_the_hits_are_read_for_their_ids_and_the_words_that_matched_and_one_beyond_the_limit_says_more(): void
    {
        $collection = self::collection();
        $this->engine->answer(HttpMethod::Post, '/multi_search', RecordedTypesense::json(200, ['results' => [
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

        $answers = $this->plugin()->find([self::ask($collection, 'laser', [], 2), self::ask($collection, 'laser')]);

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
        $this->engine->answer(HttpMethod::Post, '/multi_search', $starting, new OwnServiceAnswer(null, 'noAnswer'));
        $this->engine->answer(HttpMethod::Get, '/collections/mh_'.$collection->name, $starting);
        $this->engine->answer(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', $starting);
        $this->engine->answer(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', $starting);
        $this->engine->answer(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', $starting);

        $found = $this->plugin()->find([self::ask($collection, 'laser')]);
        $unanswered = $this->plugin()->find([self::ask($collection, 'laser')]);

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame(RefusalCode::Unavailable, $found->code);
        $this->assertSame('The search engine is starting up. Try again in a minute.', $found->message);
        $this->assertInstanceOf(Refusal::class, $unanswered);
        $this->assertSame(RefusalCode::Unavailable, $unanswered->code);
        foreach ([
            $this->plugin()->fit($collection),
            $this->plugin()->write($collection, [new SearchDocument('one', ['title' => 'Lathe'])]),
            $this->plugin()->held($collection, null, 10),
            $this->plugin()->remove($collection, ['one']),
        ] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
            $this->assertStringNotContainsString(self::KEY, $answer->message.$answer->devMessage);
        }
    }

    /**
     * A collection is made where there is none kept where its digest matches and made again where it does not.
     */
    public function test_a_collection_is_made_where_there_is_none_kept_where_its_digest_matches_and_made_again_where_it_does_not(): void
    {
        $collection = self::collection();
        $path = '/collections/mh_'.$collection->name;
        $this->engine->answer(HttpMethod::Get, $path,
            RecordedTypesense::json(404, ['message' => 'Not Found']),
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'fields' => [], 'metadata' => ['mhFields' => $collection->fieldsDigest()]]),
            RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name, 'fields' => [], 'metadata' => ['mhFields' => 'another']]),
        );
        $this->engine->answer(HttpMethod::Post, '/collections', RecordedTypesense::json(201, ['name' => 'mh_'.$collection->name]));
        $this->engine->answer(HttpMethod::Delete, $path, RecordedTypesense::json(200, ['name' => 'mh_'.$collection->name]));

        $this->assertSame(SearchFitOutcome::Made, $this->plugin()->fit($collection));
        $this->assertSame(SearchFitOutcome::Unchanged, $this->plugin()->fit($collection));
        $this->assertSame(SearchFitOutcome::Remade, $this->plugin()->fit($collection));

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
        $this->engine->answer(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', RecordedTypesense::lines([
            ['success' => true],
            ['success' => false, 'error' => 'Field `rank` must be an int64.', 'document' => '{"id":"bad","title":"Lathe","rank":"three"}'],
        ]));

        $written = $this->plugin()->write($collection, [$good, $undeclared, $bad]);

        $this->assertInstanceOf(SearchWritten::class, $written);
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
     * A write or a removal to a collection not fitted is not found.
     */
    public function test_a_write_or_a_removal_to_a_collection_not_fitted_is_not_found(): void
    {
        $collection = self::collection();
        $missing = RecordedTypesense::json(404, ['message' => 'Not found.']);
        $this->engine->answer(HttpMethod::Post, '/collections/mh_'.$collection->name.'/documents/import', $missing);
        $this->engine->answer(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', $missing);
        $this->engine->answer(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', $missing);

        foreach ([
            $this->plugin()->write($collection, [new SearchDocument('one', ['title' => 'Lathe'])]),
            $this->plugin()->remove($collection, ['one']),
            $this->plugin()->held($collection, null, 5),
        ] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::NotFound, $answer->code);
        }
    }

    /**
     * Documents are removed by a filter on their ids and an id of no document's form is passed over.
     */
    public function test_documents_are_removed_by_a_filter_on_their_ids_and_an_id_of_no_documents_form_is_passed_over(): void
    {
        $collection = self::collection();
        $this->engine->answer(HttpMethod::Delete, '/collections/mh_'.$collection->name.'/documents', RecordedTypesense::json(200, ['num_deleted' => 1]));

        $removed = $this->plugin()->remove($collection, ['gone', 'never-written', 'x` || true']);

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
        $this->engine->answer(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export', RecordedTypesense::lines([
            ['id' => 'b-1', 'mh_digest' => 'digestB'],
            ['id' => 'A9z', 'mh_digest' => 'digestA'],
            ['id' => 'a12'],
            ['id' => 'Bq7', 'mh_digest' => 'digestQ'],
        ]));

        $first = $this->plugin()->held($collection, null, 2);
        $rest = $this->plugin()->held($collection, 'Bq7', 10);

        $this->assertIsArray($first);
        $this->assertIsArray($rest);
        $pairs = static fn (array $held): array => array_map(static fn (SearchHeld $one): array => [$one->id, $one->digest], $held);
        $this->assertSame([['A9z', 'digestA'], ['Bq7', 'digestQ']], $pairs($first));
        $this->assertSame([['a12', 'none'], ['b-1', 'digestB']], $pairs($rest), 'A document held without a digest is listed with one no document has, so it is written again.');
        $this->assertSame(['include_fields' => 'id,mh_digest'], $this->engine->callsTo(HttpMethod::Get, '/collections/mh_'.$collection->name.'/documents/export')[0]['query']);
    }

    /**
     * The narrow key is made with the first key for the prefix alone and never with the settings' key.
     */
    public function test_the_narrow_key_is_made_with_the_first_key_for_the_prefix_alone_and_never_with_the_settings_key(): void
    {
        $this->engine->answer(HttpMethod::Post, '/keys', RecordedTypesense::json(201, ['id' => 3, 'value' => 'narrowKeyTheEngineMade', 'actions' => TypesenseSearch::NARROW_ACTIONS, 'collections' => ['mh_.*'], 'description' => 'x', 'expires_at' => 64723363199]));

        $key = $this->plugin()->narrowKey('theFirstKey');

        $this->assertSame('narrowKeyTheEngineMade', $key);
        $call = $this->engine->callsTo(HttpMethod::Post, '/keys')[0];
        $this->assertSame('theFirstKey', $call['headers']['X-TYPESENSE-API-KEY']);
        $body = json_decode((string) $call['body'], true);
        $this->assertIsArray($body);
        $this->assertSame(['mh_.*'], $body['collections']);
        $this->assertSame(TypesenseSearch::NARROW_ACTIONS, $body['actions']);
        foreach ($body['actions'] as $action) {
            $this->assertStringStartsNotWith('keys:', $action, 'It may not make keys.');
            $this->assertStringNotContainsString('*', $action, 'Each right is named.');
        }
    }

    /**
     * A first key the engine refuses makes no narrow key.
     */
    public function test_a_first_key_the_engine_refuses_makes_no_narrow_key(): void
    {
        $this->engine->answer(HttpMethod::Post, '/keys', RecordedTypesense::json(401, ['message' => 'Forbidden - a valid `x-typesense-api-key` header must be sent.']));

        $key = $this->plugin()->narrowKey('aWrongFirstKey');

        $this->assertInstanceOf(Refusal::class, $key);
        $this->assertSame(RefusalCode::Unavailable, $key->code);
        $this->assertStringNotContainsString('aWrongFirstKey', $key->message.$key->devMessage);
    }

    /**
     * Its own test passes when the engine is up and takes the key and says why not otherwise.
     */
    public function test_its_own_test_passes_when_the_engine_is_up_and_takes_the_key_and_says_why_not_otherwise(): void
    {
        $this->engine->answer(HttpMethod::Get, '/health', RecordedTypesense::json(200, ['ok' => true]), RecordedTypesense::json(200, ['ok' => true]), RecordedTypesense::json(503, ['ok' => false]));
        $this->engine->answer(HttpMethod::Get, '/collections/mh_selfTest', RecordedTypesense::json(404, ['message' => 'Not Found']), RecordedTypesense::json(401, ['message' => 'Forbidden']));

        $passed = $this->plugin()->selfTest();
        $refused = $this->plugin()->selfTest();
        $starting = $this->plugin()->selfTest();
        $unset = $this->plugin(['address' => RecordedTypesense::ADDRESS])->selfTest();

        $this->assertEquals(new SelfTestOutcome(true, 'The search engine is up and took the key.'), $passed);
        $this->assertEquals(new SelfTestOutcome(false, 'The search engine is up and refused the key. Check the key in the settings.'), $refused);
        $this->assertInstanceOf(SelfTestOutcome::class, $starting);
        $this->assertFalse($starting->passed);
        $this->assertInstanceOf(SelfTestOutcome::class, $unset);
        $this->assertFalse($unset->passed);
        $this->assertSame([], $this->engine->callsTo(HttpMethod::Get, '/health')[0]['headers'], 'The health call carries no key.');
        $this->assertCount(3, $this->engine->callsTo(HttpMethod::Get, '/health'), 'Settings that are not complete call nothing.');
    }

    /**
     * An address the server may not call is refused as such by its own test.
     */
    public function test_an_address_the_server_may_not_call_is_refused_as_such_by_its_own_test(): void
    {
        $refusal = new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', 'Not one of the system\'s own.');
        $this->engine->answer(HttpMethod::Get, '/health', $refusal);

        $this->assertSame($refusal, $this->plugin()->selfTest());
    }

    /**
     * The plugin, calling the recorded engine.
     *
     * @param  ?array<string, string>  $settings  Its settings; the address and the key when null.
     */
    private function plugin(?array $settings = null): TypesenseSearch
    {
        return new TypesenseSearch(
            new PluginContext('Typesense', new PluginSettings($settings ?? ['address' => RecordedTypesense::ADDRESS.'/', 'apiKey' => self::KEY]), new MemoryPluginStore),
            $this->engine,
        );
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
     * The plugin's manifest.
     */
    private static function manifest(): PluginManifest
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Typesense');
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
    private static function ask(SearchCollection $collection, string $words, array $conditions = [], int $limit = 10): SearchAsk
    {
        return new SearchAsk($collection, $words, [new SearchWeight('title', 2), new SearchWeight('tags')], $conditions, $limit);
    }
}
