<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * Installed plugins, for search (docs/design.md ADM-13, INT-2): every plugin whose folder is in place,
 * found by its name and by what it does, in plain words. A document holds those two alone, never a
 * setting's value. Only a caller who may view plugins asks, as the settings of a plugin's page ask, and
 * each line is the plugin as the registry reads it now, with its state as its page says it. A plugin that
 * is off is past.
 */
final readonly class PluginSearchSource implements SearchSource
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  Authorizer  $permissions  Whether the caller may view plugins.
     */
    public function __construct(
        private PluginRegistry $registry,
        private Authorizer $permissions,
    ) {}

    /**
     * Plugins.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Plugins;
    }

    /**
     * The permission its group asks, whose area a personal token its person narrowed must be given for the
     * group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemPluginSettingView];
    }

    /**
     * The name, and what it does.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('plugins', [SearchField::searchedText('name'), SearchField::searchedText('does')]);
    }

    /**
     * A plugin's record, which holds its state.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new PluginRecord)->getAuditRecordType()];
    }

    /**
     * The plugin itself, whose id is its record's.
     *
     * @param  ChangedRecord  $record  A plugin's record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every installed plugin, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $ids = array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $this->registry->installed());
        usort($ids, strcmp(...));

        return array_slice(array_values(array_filter($ids, static fn (string $id): bool => $after === null || strcmp($id, $after) > 0)), 0, $limit);
    }

    /**
     * Each installed plugin's name, and what it does.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $documents = [];
        foreach ($this->installed($ids) as $id => $plugin) {
            $documents[] = new SearchDocument($id, ['name' => $plugin->name(), 'does' => self::does($plugin->manifest->capability)]);
        }

        return $documents;
    }

    /**
     * The name and what it does, for a caller who may view plugins.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->mayView($caller)) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('name', 2), new SearchWeight('does')], [], $limit, $offset);
    }

    /**
     * A line for each installed plugin found: its name and its state as its page says it now, past where
     * it is off.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayView($caller)) {
            return [];
        }
        $plugins = $this->installed(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $lines = [];
        foreach ($hits as $hit) {
            $plugin = $plugins[$hit->id] ?? null;
            if ($plugin !== null) {
                $lines[] = new SearchResult($hit->id, MarkedText::marking($plugin->name(), $hit->matched['name'] ?? []), new MarkedText(self::stateWords($plugin->state)), $plugin->state === PluginState::Off);
            }
        }

        return $lines;
    }

    /**
     * The installed plugins of some ids.
     *
     * @param  list<string>  $ids  The ids.
     * @return array<string, InstalledPlugin> By the plugin's id.
     */
    private function installed(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $wanted = array_flip($ids);
        $found = [];
        foreach ($this->registry->installed() as $plugin) {
            if (isset($wanted[$plugin->id->value])) {
                $found[$plugin->id->value] = $plugin;
            }
        }

        return $found;
    }

    /**
     * What a plugin of a capability does, in plain words.
     *
     * @param  ?Capability  $capability  The capability; null for a plugin that brings only an access rule.
     */
    private static function does(?Capability $capability): string
    {
        return match ($capability) {
            null => 'Adds a check to access',
            Capability::PaymentInterface => 'Takes card payments, refunds and saved cards',
            Capability::MessageTransportInterface => 'Sends messages by email, text or chat',
            Capability::SessionPublisherInterface => 'Lists events on another site',
            Capability::ImportSourceInterface => 'Brings in people, memberships, payments, events and lists from another system',
            Capability::StorageInterface => 'Stores files: signed agreements, photos and exports',
            Capability::ChallengeInterface => 'Puts a challenge in front of a public form',
            Capability::BackupDestinationInterface => 'Keeps the backups off the server',
            Capability::LearningInterface => 'Hears from an online learning site that a person passed',
            Capability::AccessControllerInterface => 'Tells an outside door system who may enter',
            Capability::AccountingExporterInterface => 'Sends money totals to the bookkeeping system',
            Capability::AgreementSignerInterface => 'Collects signatures on agreements',
        };
    }

    /**
     * A plugin's state, in plain words.
     *
     * @param  PluginState  $state  The state.
     */
    private static function stateWords(PluginState $state): string
    {
        return match ($state) {
            PluginState::InUse => 'On',
            PluginState::Off => 'Off',
        };
    }

    /**
     * Whether the caller may view plugins.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayView(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::SystemPluginSettingView) === true;
    }
}
