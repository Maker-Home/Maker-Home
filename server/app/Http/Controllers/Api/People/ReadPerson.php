<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Permissions\ProgramFieldDecider;
use App\Http\Requests\People\ReadPersonRequest;
use App\Http\Resources\People\Person;
use App\Http\Resources\People\PersonProgramFields;
use App\Models\People\Person as PersonRecord;
use App\Services\Includes\IncludeReader;
use App\Services\People\PersonViews;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Permissions\ProgramFieldAccess;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2): one operation for every caller. Who
 * reaches the record is the permission function's, by the caller's roles or their relationship to the
 * person; the answer carries only the fields whose visibility class the caller may see.
 *
 * A caller names in `include` what to give beside the record (API-25, R577, R579): a person's messages,
 * their agreements and the people they look like, each the first page of its own list, which goes on
 * from the page's `nextCursor`. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it. A call with
 * includes is one call against the limit. Without
 * `include` the person alone is answered, at the read's own cost.
 *
 * A caller names in `program` a program whose fields they would set (EVT-1, MEM-13): the answer then carries
 * `programFields`, which of the fields it lists they may set for the person now, as the one decider answers
 * it ({@see ProgramFieldDecider::getSettableAccess()}), the answer the set through the program keeps to. A
 * program not on record answers none, as one they may set nothing through does. Without `program` it is
 * null and costs nothing.
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  ProgramFieldDecider  $programFields  Which of a program's fields the caller may set for the person.
     * @param  Programs  $programs  The program named.
     */
    public function __construct(
        private PersonViews $views,
        private IncludeReader $includes,
        private ProgramFieldDecider $programFields,
        private Programs $programs,
    ) {}

    /**
     * The person.
     *
     * @param  ReadPersonRequest  $request  The includes and the program named, and the caller.
     * @param  PersonRecord  $personId  The person the path named.
     */
    public function __invoke(ReadPersonRequest $request, PersonRecord $personId): Person
    {
        $caller = Caller::of($request);
        $id = $personId->publicId();
        $included = $request->sentInclude() ? $this->includes->read($caller, $personId, $id, $request->includes()) : null;
        $view = $this->views->of($personId, $caller);
        $programId = $request->program();
        $program = $programId === null ? null : $this->programs->record($programId);
        $programFields = $programId === null ? null : PersonProgramFields::of($programId, $program === null ? ProgramFieldAccess::none() : $this->programFields->getSettableAccess($caller, $personId, $program));

        return Person::of($view, $included, $programFields);
    }
}
