<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRecords;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\SearchAbility;
use App\Services\Audit\CommandLineActors;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\ManifestSetting;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;

/**
 * `mh search make-key`: make the server's own key at the search engine, narrower than the engine's first
 * key, and keep it as the search plugin's secret (docs/design.md ADM-13, SEC-4, INT-6). It asks for the
 * first key without showing it, hands it to the search plugin, through its guard, for that one call,
 * and keeps it nowhere. The plugin need not be in use yet: one whose key is needed cannot be put in use
 * without it, so its page is saved with its address first, then the key is made, then it is switched on. A plugin that makes such a key declares so ({@see SearchAbility::MakesNarrowKey})
 * and declares one secret setting, which holds the key it makes: the key is stored there as an admin's
 * change of the plugin's settings is, encrypted, and the trail records the change as the command line's,
 * for the person `--for` names. It prints neither key. It runs only on a terminal, since the first key
 * is typed.
 *
 *     mh search make-key --for=<person id>
 */
#[Signature('mh:search:make-key
    {--for= : The id of the person the change is made for}
    {--plugin= : The search plugin\'s id, where more than one is installed that makes a key}')]
#[Description('Make the server\'s own key at the search engine from its first key, and keep it as the search plugin\'s secret')]
final class MakeKeyCommand extends Command
{
    /**
     * Make and keep the key.
     *
     * @param  PluginRegistry  $registry  The installed plugins, one handed out guarded.
     * @param  PluginAdministration  $administration  Changes the plugin's settings.
     * @param  PersonRecords  $people  Finds the person `--for` names.
     * @param  ActorContext  $actors  Sets the command line as acting.
     * @param  CommandLineActors  $commandLine  Makes that actor.
     * @param  ConnectionInterface  $database  The change's transaction.
     */
    public function handle(PluginRegistry $registry, PluginAdministration $administration, PersonRecords $people, ActorContext $actors, CommandLineActors $commandLine, ConnectionInterface $database): int
    {
        $forOption = $this->option('for');
        $for = is_string($forOption) && $forOption !== '' ? PublicId::fromText($forOption) : null;
        if ($for === null) {
            $this->error('A write names the person it is made for: give --for=<person id>. Nothing was done.');

            return self::FAILURE;
        }
        if ($for instanceof Refusal || $people->find($for->value) === null) {
            $this->error('Nobody on file has the id --for names. Nothing was done.');

            return self::FAILURE;
        }
        $installed = $this->keyMaker($registry);
        if ($installed === null) {
            return self::FAILURE;
        }
        $setting = $this->keySetting($installed);
        if ($setting === null) {
            return self::FAILURE;
        }
        if (! $this->input->isInteractive()) {
            $this->error('The engine\'s first key is typed at a terminal: run this on one. Nothing was done.');

            return self::FAILURE;
        }
        $typed = $this->secret('The search engine\'s first key (it is not shown, and not kept)');
        $firstKey = is_string($typed) ? trim($typed) : '';
        if ($firstKey === '') {
            $this->error('No first key was typed. Nothing was done.');

            return self::FAILURE;
        }
        $plugin = $registry->searchPluginToSetUp($installed);
        $key = $plugin instanceof Refusal ? $plugin : $plugin->narrowKey($firstKey);
        unset($firstKey, $typed);
        if ($key instanceof Refusal) {
            $this->error("The key could not be made: {$key->message} Nothing was changed.");

            return self::FAILURE;
        }
        $changed = $actors->actingAs($commandLine->forPerson($for), static fn (): InstalledPlugin|Refusal => $database->transaction(static fn (): InstalledPlugin|Refusal => $administration->changeSettings($installed, [$setting->key => $key])));
        if ($changed instanceof Refusal) {
            $this->error("The key was made but could not be kept: {$changed->message} Run this again.");

            return self::FAILURE;
        }
        $this->info("The search plugin {$installed->name()} now calls the engine with a key of its own, which may do no more than search needs. Keep the first key where only the host's owner can read it.");

        return self::SUCCESS;
    }

    /**
     * The search plugin to make the key of: the one `--plugin` names, or the one installed search plugin
     * that makes a key, in whatever state, once its page has been saved; null, said, where there is none.
     *
     * @param  PluginRegistry  $registry  The installed plugins.
     */
    private function keyMaker(PluginRegistry $registry): ?InstalledPlugin
    {
        $named = $this->option('plugin');
        $makers = array_values(array_filter($registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::SearchInterface
            && $plugin->can(SearchAbility::MakesNarrowKey)
            && (! is_string($named) || $named === '' || $plugin->id->value === $named)));
        if (count($makers) !== 1) {
            $this->error($makers === []
                ? 'No installed search plugin makes a key of its own: give the search plugin a key in its settings instead. Nothing was done.'
                : 'More than one installed search plugin makes a key: name one with --plugin=<its id>. Nothing was done.');

            return null;
        }
        if ($makers[0]->recordId === null) {
            $this->error("Set the address of the search plugin {$makers[0]->name()} on its page first, then make its key. Nothing was done.");

            return null;
        }

        return $makers[0];
    }

    /**
     * The one secret setting of a plugin, which holds the key it makes; null, said, where it declares none
     * or more than one.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function keySetting(InstalledPlugin $plugin): ?ManifestSetting
    {
        $secrets = array_values(array_filter($plugin->manifest->settings, static fn (ManifestSetting $setting): bool => $setting->secret));
        if (count($secrets) !== 1) {
            $this->error("The search plugin {$plugin->name()} does not say where it keeps the key it makes. Give it a key in its settings instead. Nothing was done.");

            return null;
        }

        return $secrets[0];
    }
}
