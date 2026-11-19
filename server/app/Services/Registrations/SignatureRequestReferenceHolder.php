<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Registrations\SignatureRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of signature requests to people, for a merge (docs/design.md MEM-14): a request names
 * the instructor or admin who made it, and for an email the person its link went to, each of which moves
 * to the person kept. A check-in's request names its person as its registration does, and that moves with
 * the registration. A request made for a person keeps naming the person it was made for, who stands no
 * longer, so it has ended ({@see SignatureRequests::statusesOf()}): it is no credential for the person kept.
 */
final readonly class SignatureRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SentToPersonColumn  $sentTo  Whether a request names the person its link went to yet, and its person.
     */
    public function __construct(private SentToPersonColumn $sentTo) {}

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
     * Move each column that names the person merged: the person a link went to only once its column is
     * there, and the person asked only of a check-in's request, once its column is there.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (SignatureRequest::PERSON_COLUMNS as $column) {
            if (($column === 'sent_to_person_id' && ! $this->sentTo->isThere()) || ($column === 'person_id' && ! $this->sentTo->subjectIsThere())) {
                continue;
            }
            $named = SignatureRequest::query()->where($column, $merge->from->id);
            if ($column === 'person_id') {
                $named->whereNotNull('event_check_in_id');
            }
            foreach ($named->orderBy('id')->get() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
