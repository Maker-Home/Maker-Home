<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Contracts\OwnServiceHttp;
use App\Contracts\Search\SearchEngine;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\HttpMethod;
use App\Services\Search\GuardedSearchEngine;
use App\Services\Search\NoSearchEngine;
use App\Support\Integrations\OwnServiceResponse;
use App\Support\Refusal;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchField;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchWeight;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Search\RecordedTypesense;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The search engine the server binds (docs/design.md ADM-13, D261, OPS-21): with a host and a key in the
 * server's environment, the engine the system runs, inside its guard, set up and called at that host and
 * port with that key; with either empty, the engine of a server with none set up, whose every call
 * refuses as `unavailable` with nothing sent, and whose answer to whether it answers names the variable
 * to set. The configuration keeps the key out of a dump.
 */
final class SearchEngineBindingTest extends TestCase
{
    /** The key of the tests' engine. */
    private const string KEY = 'bindingTestKeyOfTheEngine';

    /** The recorded engine, in place of the one way to it. */
    private RecordedTypesense $http;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new RecordedTypesense;
        $this->swap(OwnServiceHttp::class, $this->http);
        $this->swap(SettingsReader::class, new StaticSettings([
            SearchSettings::FIND_SECONDS => SearchSettings::DEFAULT_FIND_SECONDS,
            SearchSettings::FAILURES_BEFORE_PAUSE => SearchSettings::DEFAULT_FAILURES_BEFORE_PAUSE,
            SearchSettings::PAUSE_SECONDS => SearchSettings::DEFAULT_PAUSE_SECONDS,
        ]));
    }

    public function test_a_host_and_a_key_give_the_guarded_engine_set_up_and_called_at_that_host_and_port_with_that_key(): void
    {
        $this->http->answer(HttpMethod::Get, '/health', RecordedTypesense::json(200, ['ok' => true]));
        $this->http->answer(HttpMethod::Get, '/collections/mh_selfTest', RecordedTypesense::json(404, ['message' => 'Not Found']));

        $engine = $this->bound('engine.test', '9100', self::KEY);

        $this->assertInstanceOf(GuardedSearchEngine::class, $engine);
        $this->assertTrue($engine->isSetUp());
        $this->assertTrue($engine->checkAvailable());
        $this->assertSame(['http://engine.test:9100/health', 'http://engine.test:9100/collections/mh_selfTest'], array_column($this->http->calls, 'address'));
        $this->assertSame(self::KEY, $this->http->calls[1]['headers']['X-TYPESENSE-API-KEY']);
    }

    public function test_the_bound_engine_shares_one_circuit_breaker_so_a_hundred_searches_of_an_engine_that_hangs_call_it_the_first_few_times(): void
    {
        $this->http->answer(HttpMethod::Post, '/multi_search', new OwnServiceResponse(null, 'noAnswer'));
        $collection = new SearchCollection('binding', [SearchField::searchedText('name')]);

        foreach (range(1, 100) as $ignored) {
            $answer = $this->bound('engine.test', '9100', self::KEY)->search([new SearchQuery($collection, 'lathe', [new SearchWeight('name')], [], 5)]);
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }

        $this->assertCount(SearchSettings::DEFAULT_FAILURES_BEFORE_PAUSE, $this->http->calls, 'An engine bound afresh for each search, as each process binds its own, still counts to the one breaker the processes share.');
    }

    public function test_the_port_is_8108_where_it_is_unset(): void
    {
        $configuration = SearchEngineConfiguration::fromValues('mh-search', null, self::KEY);

        $this->assertInstanceOf(SearchEngineConfiguration::class, $configuration);
        $this->assertSame('http://mh-search:8108', $configuration->address());
        $this->assertSame('mh-search:8108', $configuration->ownService());
    }

    /**
     * @param  ?string  $hostname  The host name.
     * @param  ?string  $port  The port.
     * @param  ?string  $key  The key.
     * @param  string  $variable  The variable named.
     */
    #[DataProvider('notSetUp')]
    public function test_a_host_or_a_key_empty_gives_no_engine_whose_every_call_refuses_and_sends_nothing(?string $hostname, ?string $port, ?string $key, string $variable): void
    {
        $engine = $this->bound($hostname, $port, $key);
        $collection = new SearchCollection('binding', [SearchField::searchedText('name')]);

        $this->assertInstanceOf(NoSearchEngine::class, $engine);
        $this->assertFalse($engine->isSetUp());
        $this->assertNull(SearchEngineConfiguration::fromValues($hostname, $port, $key));
        foreach ([
            $engine->configure($collection),
            $engine->write($collection, [new SearchDocument('one', ['name' => 'Lathe'])]),
            $engine->delete($collection, ['one']),
            $engine->list($collection, null, 10),
            $engine->count($collection),
            $engine->search([new SearchQuery($collection, 'lathe', [new SearchWeight('name')], [], 5)]),
        ] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame([RefusalCode::Unavailable, 'Search is not set up yet.', 'This server has no search engine set up.'], [$answer->code, $answer->message, $answer->devMessage]);
        }
        $answers = $engine->checkAvailable();
        $this->assertSame(RefusalCode::Unavailable, $answers->code);
        $this->assertSame("Search is not set up yet: set {$variable} in the server's environment.", $answers->message, 'It names the variable to set.');
        $this->assertSame([], $this->http->calls, 'Nothing is sent.');
    }

    /**
     * Values that leave search not set up, with the variable each names.
     *
     * @return array<string, array{?string, ?string, ?string, string}>
     */
    public static function notSetUp(): array
    {
        return [
            'no host' => [null, '8108', self::KEY, SearchEngineConfiguration::HOSTNAME_VARIABLE],
            'an empty host' => ['  ', '8108', self::KEY, SearchEngineConfiguration::HOSTNAME_VARIABLE],
            'no key' => ['mh-search', '8108', null, SearchEngineConfiguration::KEY_VARIABLE],
            'an empty key' => ['mh-search', '8108', '', SearchEngineConfiguration::KEY_VARIABLE],
            'a port that is no port' => ['mh-search', '81o8', self::KEY, SearchEngineConfiguration::PORT_VARIABLE],
            'a port past the last' => ['mh-search', '65536', self::KEY, SearchEngineConfiguration::PORT_VARIABLE],
        ];
    }

    public function test_the_key_is_kept_out_of_a_dump(): void
    {
        $configuration = SearchEngineConfiguration::fromValues('mh-search', '8108', self::KEY);

        $this->assertStringNotContainsString(self::KEY, print_r($configuration, true));
        $this->assertStringContainsString('mh-search', print_r($configuration, true));
    }

    /**
     * The engine bound with these values in the configuration.
     *
     * @param  ?string  $hostname  The host name.
     * @param  ?string  $port  The port.
     * @param  ?string  $key  The key.
     */
    private function bound(?string $hostname, ?string $port, ?string $key): SearchEngine
    {
        config(['search.hostname' => $hostname, 'search.port' => $port, 'search.key' => $key]);
        $this->app->forgetInstance(SearchEngine::class);

        return $this->app->make(SearchEngine::class);
    }
}
