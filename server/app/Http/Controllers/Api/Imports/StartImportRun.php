<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\StartImportRunRequest;
use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\PluginRegistry;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Start an import run (docs/design.md MIG-2, MIG-3, MIG-22, MIG-23, MIG-25): taken, written as waiting
 * and handed to a worker, which reads the source and ends the run with its comparison. A dry run, the
 * default, writes nothing.
 *
 * A run can be started again at any time: it writes only what the source gives and differs, and nothing
 * for a record it would not change. It never writes what this system is in charge of: the details of a
 * person who signs in here, or a membership billed here. Nothing it writes is announced as a hook. A run
 * is refused while another of the same source waits or runs.
 *
 * An integration key given the permission starts one too, and the run records the key as who started it
 * (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class StartImportRun
{
    /**
     * @param  PluginRegistry  $registry  The import sources.
     * @param  ImportRuns  $runs  Starts the run.
     * @param  HoldingNames  $names  Whether the caller may see the name of each person a run names.
     * @param  ActedByCaller  $actors  Who starts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the run keeps the key yet.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ImportRuns $runs,
        private HoldingNames $names,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start it.
     *
     * @param  StartImportRunRequest  $request  The source and whether it is a dry run.
     * @return ImportRun|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; or one with code `unknownReference` for a plugin that is not an import
     *                           source in use, or `runInProgress` while a run of the source waits or runs.
     */
    public function __invoke(StartImportRunRequest $request): ImportRun|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'start import runs', ['import_runs.started_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $plugin = $this->registry->find($request->pluginId());
        if ($plugin === null) {
            return ImportRuns::notASource();
        }
        $run = $this->runs->start($plugin, $request->dryRun(), null, $by->person?->publicId(), startedByKey: $by->key);
        if ($run instanceof Refusal) {
            return $run;
        }

        return ImportRun::of($this->runs->views([$run])[0], $this->names->idsShownTo(Caller::of($request)));
    }
}
