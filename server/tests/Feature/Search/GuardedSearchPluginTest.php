<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchFound;
use App\Contracts\Capabilities\SearchHeld;
use App\Contracts\Capabilities\SearchInterface;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\Capabilities\SearchWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\OwnServiceHttp;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\SearchFitOutcome;
use App\Services\Integrations\CheckedOwnServiceHttp;
use App\Services\Integrations\GuardedSearchPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Services\Search\SearchPlugins;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use App\Support\Search\SearchSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\Support\Integrations\FakeSearchEngine;
use Tests\Support\Integrations\FakeSearchPlugin;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * A search plugin as the core is handed it (docs/design.md INT-11, INT-13, ADM-13, SEC-48): the one search
 * plugin used is the one the setting names, or the first in use; with none, search is not set up; the
 * registry hands it out guarded; an engine that cannot be reached, a find past the search's own limit and
 * an answer the contract does not allow are each a recorded fault answered as unavailable, while every
 * other call is held to the ordinary limit; the narrow key is never asked of a plugin that does not
 * declare it; and a plugin's address of a service of the system's own is checked as it is saved.
 */
final class GuardedSearchPluginTest extends TestCase
{
    private StaticSettings $settings;

    private TestPluginFolders $folders;

    private FakeSearchEngine $engine;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $this->app->instance(LoggerInterface::class, new MemoryLogger);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->engine = new FakeSearchEngine;
        $this->app->instance(FakeSearchEngine::class, $this->engine);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
    }

    public function test_with_no_search_plugin_in_use_search_is_not_set_up(): void
    {
        $this->place('Off');

        $plugin = $this->app->make(SearchPlugins::class)->plugin();

        $this->assertNull($this->app->make(SearchPlugins::class)->used());
        $this->assertInstanceOf(Refusal::class, $plugin);
        $this->assertSame(RefusalCode::Unavailable, $plugin->code);
        $this->assertSame('Search is not set up yet.', $plugin->message);
    }

    public function test_the_plugin_used_is_the_one_the_setting_names_or_else_the_first_in_use_handed_out_guarded(): void
    {
        $first = $this->inUse($this->place('A'));
        $second = $this->inUse($this->place('B'));
        $plugins = $this->app->make(SearchPlugins::class);

        $this->assertSame($first->name(), $plugins->used()?->name(), 'The first in use, in name order.');
        $this->settings->set(SearchSettings::PLUGIN, $second->id->value);
        $handed = $plugins->plugin();

        $this->assertInstanceOf(GuardedSearchPlugin::class, $handed);
        $this->assertSame($second->name(), $handed->installed()->name(), 'The one the setting names.');
        $this->assertSame(SearchFitOutcome::Made, $handed->fit($this->collection()));
    }

    public function test_the_setting_names_only_a_search_plugin_in_use_that_fits(): void
    {
        $off = $this->place('Off');
        $on = $this->inUse($this->place('On'));
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(SearchSettings::PLUGIN, ''));
        $this->assertNull($checks->problem(SearchSettings::PLUGIN, $on->id->value));
        $this->assertSame("The search plugin {$off->name()} is off, so it searches nothing; put it in use first, then name it.", $checks->problem(SearchSettings::PLUGIN, $off->id->value));
        $this->assertSame('No installed search plugin has this id.', $checks->problem(SearchSettings::PLUGIN, 'N0Such1dAtA11xxxxxxxxx'));
        $this->assertSame([false, true, true, false], array_map(
            static fn (int $seconds): bool => $checks->problem(SearchSettings::FIND_SECONDS, $seconds) === null,
            [0, 1, SearchSettings::MOST_FIND_SECONDS, SearchSettings::MOST_FIND_SECONDS + 1],
        ));
    }

    public function test_an_engine_that_cannot_be_reached_is_a_recorded_fault_answered_as_unavailable(): void
    {
        $plugin = $this->inUse($this->place('Down'));
        $guarded = $this->guarded($plugin);
        $collection = $this->collection();
        $this->assertSame(SearchFitOutcome::Made, $guarded->fit($collection));
        $this->engine->breakDown();

        $found = $guarded->find([$this->ask($collection)]);
        $written = $guarded->write($collection, [new SearchDocument('abc', ['name' => 'Lathe'])]);

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame(RefusalCode::Unavailable, $found->code);
        $this->assertInstanceOf(Refusal::class, $written);
        $this->assertSame(1, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->where('action', 'searchInterface.find')->count(), 'The fault is recorded against the plugin.');
    }

    public function test_a_find_is_held_to_the_search_s_own_limit_and_every_other_call_to_the_ordinary_one(): void
    {
        $this->assertSame([SearchSettings::DEFAULT_FIND_SECONDS, IntegrationSettings::DEFAULT_CALL_SECONDS], [$this->settings->integer(SearchSettings::FIND_SECONDS), $this->settings->integer(IntegrationSettings::CALL_SECONDS)]);
        $guarded = $this->guarded($this->inUse($this->place('Slow')));
        $collection = $this->collection();
        $this->assertSame(SearchFitOutcome::Made, $guarded->fit($collection));
        $this->travelTo(now()->utc()->startOfSecond());
        $this->engine->takeTime(function (): void {
            $this->travel(3)->seconds();
        });

        $written = $guarded->write($collection, [new SearchDocument('abc', ['name' => 'Lathe'])]);
        $found = $guarded->find([$this->ask($collection)]);

        $this->assertInstanceOf(SearchWritten::class, $written, 'A write of three seconds is answered.');
        $this->assertInstanceOf(Refusal::class, $found, 'A find of three seconds is past the search\'s own limit.');
        $this->assertSame(RefusalCode::Unavailable, $found->code);
    }

    public function test_an_answer_the_contract_does_not_allow_is_nonsense(): void
    {
        $plugin = $this->inUse($this->place('Nonsense'));
        $guard = $this->app->make(PluginGuard::class);
        $collection = $this->collection();
        $guarded = new GuardedSearchPlugin($guard, $plugin, new readonly class implements SearchInterface
        {
            /**
             * Passes.
             */
            #[\Override]
            public function selfTest(): SelfTestOutcome
            {
                return new SelfTestOutcome(true, 'Ready.');
            }

            /**
             * Fits.
             *
             * @param  SearchCollection  $collection  The collection.
             */
            #[\Override]
            public function fit(SearchCollection $collection): SearchFitOutcome
            {
                return SearchFitOutcome::Unchanged;
            }

            /**
             * Names a document it was not given.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<SearchDocument>  $documents  The documents.
             */
            #[\Override]
            public function write(SearchCollection $collection, array $documents): SearchWritten
            {
                return new SearchWritten(['notGiven' => 'Refused.']);
            }

            /**
             * Removes.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  list<string>  $ids  The ids.
             */
            #[\Override]
            public function remove(SearchCollection $collection, array $ids): true
            {
                return true;
            }

            /**
             * Lists out of order.
             *
             * @param  SearchCollection  $collection  The collection.
             * @param  ?string  $after  The id before.
             * @param  int  $limit  The most.
             * @return list<SearchHeld>
             */
            #[\Override]
            public function held(SearchCollection $collection, ?string $after, int $limit): array
            {
                return [new SearchHeld('b', 'd'), new SearchHeld('a', 'd')];
            }

            /**
             * Answers one ask fewer.
             *
             * @param  list<SearchAsk>  $asks  The asks.
             * @return list<SearchFound>
             */
            #[\Override]
            public function find(array $asks): array
            {
                return [];
            }

            /**
             * Answers the first key back.
             *
             * @param  string  $firstKey  The first key.
             */
            #[\Override]
            public function narrowKey(#[\SensitiveParameter] string $firstKey): string
            {
                return $firstKey;
            }
        });

        $this->assertInstanceOf(Refusal::class, $guarded->write($collection, [new SearchDocument('given', ['name' => 'Lathe'])]), 'A document named that was not written is nonsense.');
        $this->assertInstanceOf(Refusal::class, $guarded->held($collection, null, 10), 'A listing out of order is nonsense.');
        $this->assertInstanceOf(Refusal::class, $guarded->find([$this->ask($collection)]), 'One answer too few is nonsense.');
        $this->assertInstanceOf(Refusal::class, $guarded->narrowKey('first-key'), 'A narrow key that is the first key is nonsense.');
        $this->assertSame(4, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->where('kind', 'nonsense')->count());
    }

    public function test_the_narrow_key_is_never_asked_of_a_plugin_that_does_not_declare_it(): void
    {
        $declares = $this->guarded($this->inUse($this->place('Narrow')));
        $silent = $this->guarded($this->inUse($this->place('Silent', ['abilities' => ['reportsMatches']])));

        $key = $declares->narrowKey('first-key');
        $this->assertIsString($key);
        $this->assertStringStartsWith('fakeNarrow', $key);
        $this->expectException(\LogicException::class);
        $silent->narrowKey('first-key');
    }

    public function test_a_plugin_s_address_of_a_service_of_the_system_s_own_is_checked_as_it_is_saved(): void
    {
        $this->app->instance(OwnServiceHttp::class, new CheckedOwnServiceHttp($this->app->make(Factory::class), new FixedHostResolver(['mh-search' => ['192.0.2.1'], 'sneaky.example.org' => ['192.0.2.1']]), ['mh-search:8108']));
        $plugin = $this->place('Address', ['settings' => [['key' => 'address', 'type' => 'ownServiceAddress', 'secret' => false, 'description' => 'Where the engine answers.']]]);
        $administration = $this->app->make(PluginAdministration::class);

        $refused = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeSettings($this->installed($plugin->name()), ['address' => 'http://sneaky.example.org:8108']));
        $saved = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeSettings($this->installed($plugin->name()), ['address' => 'http://mh-search:8108']));

        $this->assertInstanceOf(Refusal::class, $refused, 'A host the environment does not name is refused, wherever it leads.');
        $this->assertSame(RefusalCode::AddressRefused, $refused->code);
        $this->assertSame(['settings.address'], array_keys($refused->fields));
        $this->assertInstanceOf(InstalledPlugin::class, $saved, 'A service the environment names is saved.');
    }

    /**
     * Place a fake search plugin of the test's own and read the folders again.
     *
     * @param  string  $stem  The start of its name.
     * @param  array<string, mixed>  $changes  What its manifest says otherwise.
     */
    private function place(string $stem, array $changes = []): InstalledPlugin
    {
        $name = 'Search'.$stem.bin2hex(random_bytes(5));
        mkdir($this->folders->root.'/'.$name);
        file_put_contents($this->folders->root.'/'.$name.'/manifest.json', json_encode([...FakeSearchPlugin::manifest($name), ...$changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->readFolders();

        return $this->installed($name);
    }

    /**
     * Put a plugin in use as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function inUse(InstalledPlugin $plugin): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($plugin->name()), PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        return $changed;
    }

    /**
     * A plugin handed out by the registry.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function guarded(InstalledPlugin $plugin): GuardedSearchPlugin
    {
        $handed = $this->app->make(PluginRegistry::class)->searchPlugin($plugin);
        $this->assertInstanceOf(GuardedSearchPlugin::class, $handed);

        return $handed;
    }

    /**
     * An installed plugin, as the registry reads it now, by name.
     *
     * @param  string  $name  Its name.
     */
    private function installed(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed: ".json_encode(array_map(static fn (InstalledPlugin $one): ?string => $one->unfit, $this->app->make(PluginRegistry::class)->installed())));
    }

    /**
     * Read the test's plugin folders, and theirs alone, afresh.
     */
    private function readFolders(): void
    {
        $folders = new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class));
        $this->app->instance(PluginFolders::class, $folders);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(SearchPlugins::class);
    }

    /**
     * A fresh collection of one searched name.
     */
    private function collection(): SearchCollection
    {
        return new SearchCollection('guarded'.bin2hex(random_bytes(5)), [SearchField::searchedText('name')]);
    }

    /**
     * An ask of the name.
     *
     * @param  SearchCollection  $collection  The collection.
     */
    private function ask(SearchCollection $collection): SearchAsk
    {
        return new SearchAsk($collection, 'lathe', [new SearchWeight('name')], [], 5);
    }
}
