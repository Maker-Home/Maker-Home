<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of reimbursement requests to people, for a merge (docs/design.md MEM-14): a request names the
 * instructor who asked and who ended it; each moves to the person kept and nothing else changes, so a person
 * merged keeps every request of both.
 */
final readonly class ReimbursementRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a reimbursement request.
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
        foreach (ReimbursementRequest::PERSON_COLUMNS as $column) {
            foreach (ReimbursementRequest::query()->where($column, $merge->from->id)->orderBy('id')->get()->all() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
