<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Feedback\FeedbackReport;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The feedback reports' references to people, for a merge (docs/design.md MEM-14, ADM-19): a report names
 * the person who sent it and who closed it, and each moves to the person kept. Where both records sent a
 * report under the same id, the one of the person merged away keeps its sender, since the id is kept once
 * for each sender.
 */
final readonly class FeedbackReportReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a feedback report.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = FeedbackReport::query()->where('person_id', $merge->to->id)->pluck('report_uuid')->all();
        foreach (FeedbackReport::PERSON_COLUMNS as $column) {
            foreach (FeedbackReport::query()->where($column, $merge->from->id)->orderBy('id')->get() as $report) {
                if ($column === 'person_id' && in_array($report->report_uuid, $kept, true)) {
                    continue;
                }
                $report->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
