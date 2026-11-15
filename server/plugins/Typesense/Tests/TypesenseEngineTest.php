<?php

declare(strict_types=1);

namespace Plugins\Typesense\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchInterface;
use App\Enums\Integrations\SearchAbility;
use App\Services\Hooks\SystemHostResolver;
use App\Services\Integrations\CheckedOwnServiceHttp;
use Database\Fixtures\Samples\SearchSamples;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Typesense\TypesenseSearch;
use Tests\Support\Integrations\Conformance\SearchInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The Typesense plugin against the real engine of a development site, the service mh-search, in the
 * group `engine`, which the default run leaves out: run on purpose inside the server's container with
 * `mh test phpunit unit --group engine`, with the containers up. It calls the engine at the development
 * address with the development engine's first key, and is skipped where that host does not resolve.
 * Every collection it makes is a fresh one under the plugin's prefix, and it drops none, so a run leaves
 * a few small collections behind until the service's volume is removed.
 *
 * To confirm against the engine, by this suite: that an equals on a list of text matches a value whole,
 * that a negative whole number is read in a filter, how a search of a collection there is none of is
 * answered inside a multi-search, which of the key's rights lets a multi-search through, and that a
 * field outside the schema is kept and exported.
 */
#[Group('engine')]
final class TypesenseEngineTest extends SearchInterfaceConformance
{
    /**
     * The plugin, calling the development engine.
     */
    #[\Override]
    protected function plugin(): SearchInterface
    {
        $host = (string) parse_url(SearchSamples::DEVELOPMENT_ADDRESS, PHP_URL_HOST);
        if (gethostbynamel($host) === false) {
            $this->markTestSkipped("The development search engine, {$host}, is not reachable here: run this group inside the server's container with the containers up.");
        }
        $port = (int) parse_url(SearchSamples::DEVELOPMENT_ADDRESS, PHP_URL_PORT);

        return new TypesenseSearch(
            new PluginContext('Typesense', new PluginSettings(['address' => SearchSamples::DEVELOPMENT_ADDRESS, 'apiKey' => SearchSamples::DEVELOPMENT_KEY]), new MemoryPluginStore),
            new CheckedOwnServiceHttp(new Factory, new SystemHostResolver, ["{$host}:{$port}"]),
        );
    }

    /**
     * The abilities the plugin's manifest declares: all three.
     *
     * @return list<SearchAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return SearchAbility::cases();
    }

    /**
     * The narrow key the engine makes from its first key may do what the plugin does with it.
     */
    public function test_the_narrow_key_the_engine_makes_fits_and_finds_and_cannot_make_a_key(): void
    {
        $narrow = $this->plugin()->narrowKey(SearchSamples::DEVELOPMENT_KEY);
        $this->assertIsString($narrow);
        $host = (string) parse_url(SearchSamples::DEVELOPMENT_ADDRESS, PHP_URL_HOST);
        $port = (int) parse_url(SearchSamples::DEVELOPMENT_ADDRESS, PHP_URL_PORT);
        $plugin = new TypesenseSearch(
            new PluginContext('Typesense', new PluginSettings(['address' => SearchSamples::DEVELOPMENT_ADDRESS, 'apiKey' => $narrow]), new MemoryPluginStore),
            new CheckedOwnServiceHttp(new Factory, new SystemHostResolver, ["{$host}:{$port}"]),
        );

        $collection = $this->fitted($plugin);
        $this->assertIsArray($plugin->held($collection, null, 10));
        $answers = $plugin->find([$this->ask($collection, 'anything')]);
        $this->assertIsArray($answers);
        $this->assertInstanceOf(SearchFound::class, $answers[0], 'The narrow key searches.');
        $this->assertIsNotString($plugin->narrowKey($narrow), 'The narrow key cannot make a key.');
    }
}
