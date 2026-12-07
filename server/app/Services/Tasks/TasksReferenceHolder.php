<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Tasks\TaskAssignment;
use App\Models\Tasks\TaskNote;
use App\Models\Tasks\TaskResolution;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The task lists' references to people, for a merge (docs/design.md MEM-14, QUE-2): who a task is assigned to,
 * who wrote a note, who resolved a task, and the task a note or an assignment was left on where that task is about
 * the person merged. A resolution is kept as written, so its one move goes through the row's audit path
 * ({@see KeptAsWritten::movePersonReference()}).
 * All move to the person kept, through each record's audit path, so the person kept is still assigned
 * the tasks the merged record was, is named on the notes it wrote, and has on their own task what was left
 * on the merged record's. One task has one assignment at most, so an assignment never says twice what another says.
 */
final readonly class TasksReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every assignment, note and resolution of the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (TaskAssignment::query()->where('person_id', $from)->orderBy('id')->get() as $assignment) {
            $assignment->person_id = $to;
            $assignment->save();
        }
        foreach (TaskNote::query()->where('person_id', $from)->orderBy('id')->get() as $note) {
            $note->person_id = $to;
            $note->save();
        }
        foreach (TaskResolution::query()->where('resolved_by_person_id', $from)->orderBy('id')->get() as $resolution) {
            $resolution->movePersonReference('resolved_by_person_id', $merge);
        }
        $this->moveItemsAbout($merge);
    }

    /**
     * Move what was left on the tasks about the person merged to the tasks about the person kept: every
     * note, and each assignment where the kept person's task in that task list has none. An assignment the kept
     * person's task already has wins, and the other is removed, since one task has one assignment.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    private function moveItemsAbout(PersonMerge $merge): void
    {
        $about = static fn (string $personId): \Closure => static function (Builder $rows) use ($personId): void {
            $rows->where('record_type', TaskRecordType::Person->value)->where('record_reference', $personId);
        };
        [$from, $to] = [$merge->from->public_id, $merge->to->public_id];
        foreach (TaskNote::query()->where($about($from))->orderBy('id')->get() as $note) {
            $note->record_reference = $to;
            $note->save();
        }
        foreach (TaskAssignment::query()->where($about($from))->orderBy('id')->get() as $assignment) {
            if (TaskAssignment::query()->where('task_list_key', $assignment->task_list_key->value)->where($about($to))->exists()) {
                $assignment->delete();

                continue;
            }
            $assignment->record_reference = $to;
            $assignment->save();
        }
    }
}
