<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\InstructorPay\SessionPayShare;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of a class's shares of pay to people, for a merge (docs/design.md MEM-14, INS-3): a
 * share names its instructor, and moves to the person kept. Where the person kept has a share of the same
 * class already, the percent of the person merged is added to theirs and the share merged is removed, so
 * the class's shares still total 100. A share a class kept when its attendance was submitted is kept as
 * written and moves alone: two shares of one person of a class are then read as one, added together. While
 * the migration that adds what is kept is pending, there is none to move.
 */
final readonly class PayShareReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables of what is kept are there yet.
     */
    public function __construct(private PayArrangementTables $tables) {}

    /**
     * A merge is never refused for a share.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each share of the person merged, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = [];
        foreach (SessionPayShare::query()->where('person_id', $merge->to->id)->orderBy('id')->get()->all() as $share) {
            $kept[$share->session_id] = $share;
        }
        foreach (SessionPayShare::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $share) {
            $theirs = $kept[$share->session_id] ?? null;
            if ($theirs instanceof SessionPayShare) {
                $theirs->percent += $share->percent;
                $share->delete();
                $theirs->save();

                continue;
            }
            $share->person_id = $merge->to->id;
            $share->save();
        }
        if (! $this->tables->keptAreThere()) {
            return;
        }
        foreach (SubmittedPayShare::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $kept) {
            $kept->movePersonReference('person_id', $merge);
        }
    }
}
