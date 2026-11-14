<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Reports\Export;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The reports part's references to people, for a merge (docs/design.md MEM-14): the person each saved
 * view, kept run and export is for, and who made each schedule, all move to the person kept. Nothing of
 * reports stands in a merge's way.
 */
final readonly class ReportsReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  ReportSchedules  $schedules  The schedules.
     * @param  ReportRuns  $runs  The kept runs.
     */
    public function __construct(
        private SavedViews $views,
        private ReportSchedules $schedules,
        private ReportRuns $runs,
    ) {}

    /**
     * Nothing of reports stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every reference to the person merged away to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        $this->views->movePerson($from, $to);
        $this->schedules->movePerson($from, $to);
        $this->runs->movePerson($from, $to);
        foreach (Export::query()->where('person_id', $from)->orderBy('id')->get() as $export) {
            $export->fill(['person_id' => $to]);
            $export->save();
        }
    }
}
