<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Registrations\SignatureRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of signature requests to people, for a merge (docs/design.md MEM-14): a request names
 * the instructor or admin who made it, which moves to the person kept. The person it is for is named
 * through its check-in, which moves with the registration.
 */
final readonly class SignatureRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a request.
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
        foreach (SignatureRequest::PERSON_COLUMNS as $column) {
            foreach (SignatureRequest::query()->where($column, $merge->from->id)->orderBy('id')->get() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
