<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\StartImportRunRequest;
use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\PluginRegistry;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Start an import run: it is written as waiting and handed to a worker, which reads the source and ends the
 * run with its comparison (MIG-2, MIG-3, MIG-6).
 *
 * A dry run, the default, writes nothing. A run is a full run unless the caller asks for an incremental
 * one: a full run reads the whole source and ends with its comparison; an incremental run brings what
 * changed at the source since the newest finished run, and is refused with `fullRunNeeded` while no full
 * run of the source that wrote what it read has finished. A run can be started again at any time: it
 * writes only what the source gives and differs, never what this system is in charge of (MIG-25), and
 * announces nothing (MIG-22). A run is refused while another of the same source waits or runs. An
 * integration key given the permission starts one too, and the run records the key as who started it
 * (API-22).
 */
final readonly class StartImportRun
{
    /**
     * @param  PluginRegistry  $registry  The import sources.
     * @param  ImportRuns  $runs  Starts the run.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ActedByCaller  $actors  Who starts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the run keeps the key yet.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ImportRuns $runs,
        private PersonMentions $mentions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start it.
     *
     * @return ImportRun|Refusal A refusal: `unavailable` for a key while the migration that keeps it is pending; `unknownReference` for a plugin that is not an import
     *                           source in use; `runInProgress` while a run of the source waits or runs; `fullRunNeeded` for an incremental run before a full run finished.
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
        $run = $this->runs->start($plugin, $request->dryRun(), null, $by->person?->publicId(), startedByKey: $by->key, type: $request->type());
        if ($run instanceof Refusal) {
            return $run;
        }

        return ImportRun::of($this->runs->views([$run])[0], $this->mentions->idsGivenTo(Caller::of($request)));
    }
}
