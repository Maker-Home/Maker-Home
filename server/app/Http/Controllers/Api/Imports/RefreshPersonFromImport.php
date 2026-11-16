<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Http\Resources\Imports\ImportRun;
use App\Models\People\Person;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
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
 */
final readonly class RefreshPersonFromImport
{
    /**
     * @param  ImportLinks  $links  Which source the person came from.
     * @param  ImportRuns  $runs  Starts the run.
     * @param  HoldingNames  $names  Whether the caller may see the name of each person a run names.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private HoldingNames $names,
    ) {}

    /**
     * Start the run.
     *
     * @param  Request  $request  The call, which names its caller.
     * @param  Person  $personId  The person the path named.
     * @return ImportRun|Refusal A refusal with code `notFound` for a person who came from no source in
     *                           use, or `runInProgress` while a run of that source waits or runs.
     */
    public function __invoke(Request $request, Person $personId): ImportRun|Refusal
    {
        $plugin = null;
        foreach ($this->runs->sources() as $source) {
            if ($plugin === null && $source->recordId !== null && $this->links->isLinked($source->recordId, ImportLinkType::Person, $personId->id)) {
                $plugin = $source;
            }
        }
        if ($plugin === null) {
            return StandardRefusals::notFound();
        }
        $run = $this->runs->start($plugin, false, $personId, Caller::of($request)->personId);
        if ($run instanceof Refusal) {
            return $run;
        }

        return ImportRun::of($this->runs->views([$run])[0], $this->names->idsShownTo(Caller::of($request)));
    }
}
