<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\Imports\ImportRun;
use App\Models\People\Person;
use App\Services\Imports\ImportRuns;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a run that brought one person up to date, under the permission that starts one: whether it finished
 * or failed, and why (MIG-29).
 *
 * A run that waits or runs while nobody works it, its worker gone or never come, reads as failed, saying
 * which, as the next start of its source would record it. A run that was not a refresh of that person is
 * answered as not found.
 */
final readonly class ReadPersonImportRefresh
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private ImportRuns $runs,
        private PersonMentions $mentions,
    ) {}

    /**
     * The run.
     *
     * @return ImportRun|Refusal A refusal with code `notFound` for a run that did not bring this person up to date.
     */
    public function __invoke(Request $request, Person $personId, ImportRunRecord $importRunId): ImportRun|Refusal
    {
        if ($importRunId->personId !== $personId->id) {
            return StandardRefusals::notFound();
        }

        return ImportRun::of($this->runs->views([$this->runs->asNow($importRunId)])[0], $this->mentions->idsGivenTo(Caller::of($request)));
    }
}
