<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\OwnServiceHttp;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Search\SearchCopy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A chapter of the sample set: the search engine of a development site put in use, so the site can search
 * once its copy is built (docs/design.md ADM-13, OPS-6). The engine is the service mh-search of the
 * development file, reached at {@see DEVELOPMENT_ADDRESS} with the development engine's first key, a
 * development value only, which the development file gives the engine. On a developer's machine the first
 * key is the plugin's key: a production host makes a narrow key from its own first key instead.
 *
 * It runs only where that address is one the server may call, which it is where the environment names
 * the engine as a service of the system's own, so a test run and a host with no engine are left as they
 * are; and only where no other search plugin is in use. It sets the address and the key of the search
 * plugin whose settings are an address of a service of the system's own and a secret key, puts it in
 * use where it is not, and ends by rebuilding the engine's copy from the records just loaded, so the site
 * can search at once. It makes no record. What it did is said in one line of the load's output.
 */
final class SearchSamples implements SampleChapterOutside
{
    /** The development engine's address, as the server's services reach it. */
    public const string DEVELOPMENT_ADDRESS = 'http://mh-search:8108';

    /** The development engine's first key, a development value only, in the development file too. */
    public const string DEVELOPMENT_KEY = 'developmentSearchKeyForDevelopmentOnly';

    /** The setting that holds the engine's address. */
    private const string ADDRESS_SETTING = 'address';

    /** The setting that holds the key. */
    private const string KEY_SETTING = 'apiKey';

    /** What the load's line says it did. */
    private string $did = 'search: not set up, since this machine has no search engine of its own';

    /**
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Sets the plugin up and puts it in use.
     * @param  OwnServiceHttp  $http  Whether the engine's address may be called here.
     * @param  ConnectionInterface  $database  The transaction of each change.
     * @param  SearchCopy  $copy  Builds the engine's copy of the records.
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly PluginAdministration $administration,
        private readonly OwnServiceHttp $http,
        private readonly ConnectionInterface $database,
        private readonly SearchCopy $copy,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'search';
    }

    /**
     * What it did.
     */
    #[\Override]
    public function words(): string
    {
        return $this->did;
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Nothing as the load catches up.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Set the search plugin up and put it in use, after the walk, so nothing of the walk is sent to the
     * engine one record at a time, then build the copy from the records whole.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function outside(SampleContext $context): int
    {
        if ($this->http->check(self::DEVELOPMENT_ADDRESS) !== true) {
            return 0;
        }
        $plugin = $this->plugin();
        if ($plugin === null) {
            return 0;
        }
        $set = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeSettings($plugin, [self::ADDRESS_SETTING => self::DEVELOPMENT_ADDRESS, self::KEY_SETTING => self::DEVELOPMENT_KEY]));
        if (! $set instanceof InstalledPlugin) {
            $this->did = 'search: not set up, since the search plugin\'s settings could not be saved';

            return 0;
        }
        if ($set->state !== PluginState::InUse) {
            $changed = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($set, PluginState::InUse));
            if (! $changed instanceof InstalledPlugin) {
                $this->did = 'search: set up, and not in use, since the search plugin could not be put in use';

                return 0;
            }
        }
        $built = $this->copy->rebuild();
        $this->did = match (true) {
            $built instanceof Refusal => "search: set up and in use, and its copy could not be built: {$built->message} Run mh search rebuild once the engine answers.",
            $built === null => 'search: set up and in use, and another run is building its copy now',
            default => 'search: the search engine on this machine is set up and in use, and its copy is built',
        };

        return 0;
    }

    /**
     * The search plugin to set up: the one whose settings are an address of a service of the system's own
     * and a secret key; null where there is none, or another search plugin is in use.
     */
    private function plugin(): ?InstalledPlugin
    {
        $found = null;
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::SearchInterface) {
                continue;
            }
            $fits = $plugin->manifest->setting(self::ADDRESS_SETTING)?->type === PluginSettingType::OwnServiceAddress
                && $plugin->manifest->setting(self::KEY_SETTING)?->secret === true;
            if ($fits && $found === null) {
                $found = $plugin;
            } elseif ($plugin->state === PluginState::InUse) {
                $this->did = 'search: not set up, since another search plugin is in use';

                return null;
            }
        }
        if ($found === null) {
            $this->did = 'search: not set up, since no search plugin on this machine reaches a search engine of its own';
        }

        return $found;
    }
}
