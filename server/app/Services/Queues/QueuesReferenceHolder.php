<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Queues\QueueRecordType;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Queues\QueueItemAssignment;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemResolution;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The queues' references to people, for a merge (docs/design.md MEM-14, QUE-2): who an item is assigned to,
 * who wrote a note, who resolved an item, and the item a note or an assignment was left on where that item is about
 * the person merged. A resolution is kept as written, so its one move goes through the row's audit path
 * ({@see KeptAsWritten::movePersonReference()}).
 * All move to the person kept, through each record's audit path, so the person kept is still assigned
 * the items the merged record was, is named on the notes it wrote, and has on their own item what was left
 * on the merged record's. One item has one assignment at most, so an assignment never says twice what another says.
 */
final readonly class QueuesReferenceHolder implements PersonReferenceHolder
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
        foreach (QueueItemAssignment::query()->where('person_id', $from)->orderBy('id')->get() as $assignment) {
            $assignment->person_id = $to;
            $assignment->save();
        }
        foreach (QueueItemNote::query()->where('person_id', $from)->orderBy('id')->get() as $note) {
            $note->person_id = $to;
            $note->save();
        }
        foreach (QueueItemResolution::query()->where('resolved_by_person_id', $from)->orderBy('id')->get() as $resolution) {
            $resolution->movePersonReference('resolved_by_person_id', $merge);
        }
        $this->moveItemsAbout($merge);
    }

    /**
     * Move what was left on the items about the person merged to the items about the person kept: every
     * note, and each assignment where the kept person's item in that queue has none. An assignment the kept
     * person's item already has wins, and the other is removed, since one item has one assignment.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    private function moveItemsAbout(PersonMerge $merge): void
    {
        $about = static fn (string $personId): \Closure => static function (Builder $rows) use ($personId): void {
            $rows->where('record_type', QueueRecordType::Person->value)->where('record_reference', $personId);
        };
        [$from, $to] = [$merge->from->public_id, $merge->to->public_id];
        foreach (QueueItemNote::query()->where($about($from))->orderBy('id')->get() as $note) {
            $note->record_reference = $to;
            $note->save();
        }
        foreach (QueueItemAssignment::query()->where($about($from))->orderBy('id')->get() as $assignment) {
            if (QueueItemAssignment::query()->where('queue_key', $assignment->queue_key->value)->where($about($to))->exists()) {
                $assignment->delete();

                continue;
            }
            $assignment->record_reference = $to;
            $assignment->save();
        }
    }
}
