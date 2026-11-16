<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Queues\QueueRecordType;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemTake;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The queues' references to people, for a merge (docs/design.md MEM-14, QUE-2): who took an item and who
 * wrote a note, and the item a note or a take was left on where that item is about the person merged.
 * All move to the person kept, through each record's audit path, so the person kept still holds the
 * items the merged record took, is named on the notes it wrote, and has on their own item what was left
 * on the merged record's. One item has one take at most, so a take never says twice what another says.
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
     * Move every take and note of the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (QueueItemTake::query()->where('person_id', $from)->orderBy('id')->get() as $take) {
            $take->person_id = $to;
            $take->save();
        }
        foreach (QueueItemNote::query()->where('person_id', $from)->orderBy('id')->get() as $note) {
            $note->person_id = $to;
            $note->save();
        }
        $this->moveItemsAbout($merge);
    }

    /**
     * Move what was left on the items about the person merged to the items about the person kept: every
     * note, and each take where the kept person's item in that queue has none. A take the kept person's
     * item already has wins, and the other is removed, since one item has one take.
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
        foreach (QueueItemTake::query()->where($about($from))->orderBy('id')->get() as $take) {
            if (QueueItemTake::query()->where('queue_key', $take->queue_key->value)->where($about($to))->exists()) {
                $take->delete();

                continue;
            }
            $take->record_reference = $to;
            $take->save();
        }
    }
}
