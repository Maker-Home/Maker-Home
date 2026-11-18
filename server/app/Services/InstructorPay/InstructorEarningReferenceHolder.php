<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of what instructors earned to people, for a merge (docs/design.md MEM-14): a line names
 * its instructor and who made it by hand, and an approval who gave it; each moves to the person kept and
 * nothing else changes, so a person merged keeps every line of both, read together.
 */
final readonly class InstructorEarningReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     */
    public function __construct(private PayArrangementTables $tables) {}

    /**
     * A merge is never refused for a line.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->tables->earningsAreThere()) {
            return;
        }
        foreach (InstructorEarning::personColumns() as $column) {
            foreach (InstructorEarning::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $line) {
                $line->movePersonReference($column, $merge);
            }
        }
        foreach (InstructorEarningApproval::query()->where('approved_by_person_id', $merge->from->id)->orderBy('id')->get()->all() as $approval) {
            $approval->movePersonReference('approved_by_person_id', $merge);
        }
    }
}
