<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Integrations\PluginPageSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Http\Resources\Imports\ImportRunsSection;
use App\Http\Resources\Plugins\PluginSection;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;

/**
 * What the imports part adds to the page of each import source (MIG-3, INT-6): the section of its runs,
 * which says which of the import's acts the caller may take and how many records wait for a person. Shown
 * to a caller who may view imports. It reads the runs and writes nothing.
 */
final readonly class ImportSourcePage implements PluginPageSource
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  Authorizer  $permissions  Which acts the caller may take.
     */
    public function __construct(
        private ImportRuns $runs,
        private Authorizer $permissions,
    ) {}

    /**
     * An import source's.
     */
    #[\Override]
    public function capability(): Capability
    {
        return Capability::ImportSourceInterface;
    }

    /**
     * The permission to view imports.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemImportRunView];
    }

    /**
     * None: the section of its runs says what there is to say.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     * @return list<PluginFact>
     */
    #[\Override]
    public function listFacts(InstalledPlugin $plugin): array
    {
        return [];
    }

    /**
     * The section of its runs, with the acts the caller may take.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function getSection(InstalledPlugin $plugin, Caller $caller): PluginSection
    {
        $finished = $plugin->recordId === null ? null : $this->runs->latestFinished($plugin->recordId);

        return PluginSection::ofImportRuns(new ImportRunsSection(
            $plugin->id,
            $this->permissions->checkOperation($caller, Permission::SystemImportRunCreate) === true,
            $this->permissions->checkOperation($caller, Permission::SystemImportLinkCreate) === true,
            $this->permissions->checkOperation($caller, Permission::SystemImportLinkDelete) === true,
            $this->permissions->checkOperation($caller, Permission::MembersImportRefreshCreate) === true,
            $finished === null ? 0 : $this->runs->waitingForAPerson($finished),
        ));
    }
}
