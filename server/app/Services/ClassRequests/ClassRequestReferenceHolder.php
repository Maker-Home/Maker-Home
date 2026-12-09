<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\ClassRequests\ClassRequest;
use App\Models\ClassRequests\ClassRequestMessage;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The class requests' references to people, for a merge (docs/design.md MEM-14): a request names its
 * person and who ended it, and a message of a suggestion's thread who wrote it, and each moves to the person
 * kept. Where both records hold an open request for
 * one course, the later of the two is first ended as withdrawn, so the person kept holds one.
 */
final readonly class ClassRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ClassRequests  $requests  Ends the later of two requests.
     */
    public function __construct(private ClassRequests $requests) {}

    /**
     * A merge is never refused for a class request.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two open requests for one course, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->requests->beforeMerge($merge->from, $merge->to);
        foreach (ClassRequest::PERSON_COLUMNS as $column) {
            foreach (ClassRequest::query()->where($column, $merge->from->id)->orderBy('id')->get() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        foreach (ClassRequestMessage::query()->where('written_by_person_id', $merge->from->id)->orderBy('id')->get() as $message) {
            $message->movePersonReference('written_by_person_id', $merge);
        }
    }
}
