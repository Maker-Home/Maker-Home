<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Broadcasts\Broadcast;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The broadcasts part's references to people, for a merge (docs/design.md MEM-14): who made a broadcast and who
 * ordered its send move to the person kept, through the audit path, and so does each recipient of a send
 * under way. Nothing refuses a merge.
 */
final readonly class BroadcastReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  BroadcastRecipients  $recipients  The recipients of the sends.
     */
    public function __construct(private BroadcastRecipients $recipients) {}

    /**
     * Nothing here refuses a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the broadcasts' makers and orderers, and the recipients.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $from = $merge->from->id;
        foreach (Broadcast::query()->where('made_by_person_id', $from)->orWhere('ordered_by_person_id', $from)->orderBy('id')->lockForUpdate()->get() as $broadcast) {
            if ($broadcast->made_by_person_id === $from) {
                $broadcast->made_by_person_id = $merge->to->id;
            }
            if ($broadcast->ordered_by_person_id === $from) {
                $broadcast->ordered_by_person_id = $merge->to->id;
            }
            $broadcast->save();
        }
        $this->recipients->moveForMerge($merge);
    }
}
