<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Blasts\Blast;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The blasts part's references to people, for a merge (docs/design.md MEM-14): who made a blast and who
 * ordered its send move to the person kept, through the audit path, and so does each recipient of a send
 * under way. Nothing refuses a merge.
 */
final readonly class BlastReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  BlastRecipients  $recipients  The recipients of the sends.
     */
    public function __construct(private BlastRecipients $recipients) {}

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
     * Move the blasts' makers and orderers, and the recipients.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $from = $merge->from->id;
        foreach (Blast::query()->where('made_by_person_id', $from)->orWhere('ordered_by_person_id', $from)->orderBy('id')->lockForUpdate()->get() as $blast) {
            if ($blast->made_by_person_id === $from) {
                $blast->made_by_person_id = $merge->to->id;
            }
            if ($blast->ordered_by_person_id === $from) {
                $blast->ordered_by_person_id = $merge->to->id;
            }
            $blast->save();
        }
        $this->recipients->moveForMerge($merge);
    }
}
