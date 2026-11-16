<?php

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Contracts\Search\SearchEngine;
use App\Services\Hooks\SystemHostResolver;
use App\Services\Integrations\CheckedOwnServiceHttp;
use App\Services\Search\TypesenseSearchEngine;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchSettings;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Search\MemoryCircuitBreaker;
use Tests\Support\Search\SearchEngineConformance;
use Tests\Support\StaticSettings;

/**
 * The code that speaks to Typesense against the real engine of a development site, the service mh-search,
 * in the group `engine`, which the default run leaves out: run on purpose inside the server's container
 * with `mh test phpunit unit --group engine`, with the containers up. It calls the engine at the
 * development host and port with the development engine's key, the values the development file gives the
 * server, and is skipped where that host does not resolve. Every collection it makes is a fresh one under
 * the server's prefix, and it drops none, so a run leaves a few small collections behind until the
 * service's volume is removed.
 *
 * To confirm against the engine, by this suite: that an equals on a list of text matches a value whole,
 * that a negative whole number is read in a filter, how a search of a collection there is none of is
 * answered inside a multi-search, and that a field outside the schema is kept and exported.
 */
#[Group('engine')]
final class TypesenseLiveEngineTest extends SearchEngineConformance
{
    /** The development engine's host, as the server's services reach it. */
    public const string HOSTNAME = 'mh-search';

    /** The development engine's port. */
    public const int PORT = 8108;

    /** The development engine's key, a development value only, in the development file too. */
    public const string KEY = 'developmentSearchKeyForDevelopmentOnly';

    /**
     * The engine's code, calling the development engine.
     */
    #[\Override]
    protected function engine(): SearchEngine
    {
        if (gethostbynamel(self::HOSTNAME) === false) {
            $this->markTestSkipped('The development search engine, '.self::HOSTNAME.', is not reachable here: run this group inside the server\'s container with the containers up.');
        }
        $configuration = SearchEngineConfiguration::fromValues(self::HOSTNAME, self::PORT, self::KEY);
        $this->assertInstanceOf(SearchEngineConfiguration::class, $configuration);

        $settings = new StaticSettings([
            SearchSettings::FIND_SECONDS => SearchSettings::DEFAULT_FIND_SECONDS,
            SearchSettings::FAILURES_BEFORE_PAUSE => SearchSettings::DEFAULT_FAILURES_BEFORE_PAUSE,
            SearchSettings::PAUSE_SECONDS => SearchSettings::DEFAULT_PAUSE_SECONDS,
        ]);

        return new TypesenseSearchEngine(
            $configuration,
            new CheckedOwnServiceHttp(new Factory, new SystemHostResolver, [$configuration->ownService()]),
            $settings,
            MemoryCircuitBreaker::make($settings),
        );
    }
}
