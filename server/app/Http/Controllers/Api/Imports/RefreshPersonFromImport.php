<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Http\Resources\Imports\ImportRun;
use App\Models\People\Person;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Bring one person up to date from the import source they came from (docs/design.md MIG-29): a run of
 * that source kept to the person and their memberships, started now and handed to a worker, which
 * writes what it finds. A person who came from no source is answered as not found, as the record would
 * be to a caller who may not reach it.
 *
 * An integration key given the permission starts one too, and the run records the key as who started it
 * (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class RefreshPersonFromImport
{
    /**
     * @param  ImportLinks  $links  Which source the person came from.
     * @param  ImportRuns  $runs  Starts the run.
     * @param  HoldingNames  $names  Whether the caller may see the name of each person a run names.
     * @param  ActedByCaller  $actors  Who starts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the run keeps the key yet.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private HoldingNames $names,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start the run.
     *
     * @param  Request  $request  The call, which names its caller.
     * @param  Person  $personId  The person the path named.
     * @return ImportRun|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; or one with code `notFound` for a person who came from no source in
     *                           use, or `runInProgress` while a run of that source waits or runs.
     */
    public function __invoke(Request $request, Person $personId): ImportRun|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'bring people up to date from an import', ['import_runs.started_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $plugin = null;
        foreach ($this->runs->sources() as $source) {
            if ($plugin === null && $source->recordId !== null && $this->links->isLinked($source->recordId, ImportLinkType::Person, $personId->id)) {
                $plugin = $source;
            }
        }
        if ($plugin === null) {
            return StandardRefusals::notFound();
        }
        $run = $this->runs->start($plugin, false, $personId, $by->person?->publicId(), startedByKey: $by->key);
        if ($run instanceof Refusal) {
            return $run;
        }

        return ImportRun::of($this->runs->views([$run])[0], $this->names->idsShownTo(Caller::of($request)));
    }
}
