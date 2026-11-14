<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * When an import source last brought a record here (docs/design.md MIG-29), derived from its runs and
 * never stored, the one answer a person's freshness and a membership's share: the latest end of a
 * finished run, not a dry one, that brought it. A refresh of one of the people the record is about
 * brought it. A run of the whole source brought it unless that run is the newest of its source and
 * lists every one of the record's references as gone or as not placed, so a record the source no longer
 * gives, or could not place, does not read as brought the minute that run ended. A refused record is not
 * told apart: a run's lines do not say which of them are refusals.
 */
final readonly class ImportedRecordsBrought
{
    /**
     * @param  WorkingStore  $store  Reads the runs and their lines.
     * @param  ImportLinkColumns  $columns  Whether a line says it is gone yet, which the migration that lets a link end adds.
     */
    public function __construct(private WorkingStore $store, private ImportLinkColumns $columns) {}

    /**
     * When some sources last brought a record.
     *
     * @param  list<int>  $providerIds  The sources a live link of the record is from.
     * @param  string  $kind  The kind the runs' lines name it by: `people` or `memberships`.
     * @param  list<string>  $references  The sources' ids of the records that lead to it.
     * @param  list<int>  $personIds  The people whose refresh brings it, by row key.
     */
    public function at(array $providerIds, string $kind, array $references, array $personIds): ?\DateTimeImmutable
    {
        if ($providerIds === []) {
            return null;
        }
        $finished = fn (): Builder => $this->store->table(WorkingTable::ImportRuns)->whereIn('provider_id', $providerIds)
            ->where('state', ImportRunState::Finished->value)->where('dry_run', false);
        $latest = $personIds === [] ? null : $finished()->whereIn('person_id', $personIds)->max('finished_at');
        $newest = [];
        foreach ($providerIds as $providerId) {
            $id = $finished()->where('provider_id', $providerId)->whereNull('person_id')->max('id');
            if ($id !== null) {
                $newest[] = (int) $id;
            }
        }
        $wanted = array_values(array_unique($references));
        foreach ($newest as $runId) {
            $listed = ! $this->columns->ends() ? 0 : $this->store->table(WorkingTable::ImportUnplacedRecords)->where('import_run_id', $runId)->where('kind', $kind)
                ->whereIn('source_reference', $wanted)->where(static fn (Builder $line): Builder => $line->where('not_placed', true)->orWhere('gone', true))
                ->distinct()->count('source_reference');
            if ($wanted !== [] && $listed >= count($wanted)) {
                continue;
            }
            $whole = $finished()->where('id', $runId)->value('finished_at');
            $latest = is_string($whole) && (! is_string($latest) || CarbonImmutable::parse($whole) > CarbonImmutable::parse($latest)) ? $whole : $latest;
        }

        return is_string($latest) ? CarbonImmutable::parse($latest)->utc()->toDateTimeImmutable() : null;
    }
}
