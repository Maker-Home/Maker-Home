<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The session requests' references to people, for a merge (docs/design.md MEM-14): a request names its
 * person and who ended it, and a message of a suggestion's thread who wrote it, and each moves to the person
 * kept. Where both records hold an open request for
 * one program, the later of the two is first ended as withdrawn, so the person kept holds one.
 */
final readonly class SessionRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SessionRequests  $requests  Ends the later of two requests.
     */
    public function __construct(private SessionRequests $requests) {}

    /**
     * A merge is never refused for a session request.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two open requests for one program, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->requests->beforeMerge($merge->from, $merge->to);
        foreach (SessionRequest::PERSON_COLUMNS as $column) {
            foreach (SessionRequest::query()->where($column, $merge->from->id)->orderBy('id')->get() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        foreach (SessionRequestMessage::query()->where('written_by_person_id', $merge->from->id)->orderBy('id')->get() as $message) {
            $message->movePersonReference('written_by_person_id', $merge);
        }
    }
}
