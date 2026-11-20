<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\ReadPersonRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\Audit\SensitiveReads;
use App\Services\Includes\IncludeReader;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2, AUD-2): one operation for every caller. Who
 * reaches the record is the permission function's, by the caller's roles or their relationship to the
 * person; the answer carries only the fields whose visibility class the caller may see.
 *
 * A caller who sees any of the person's fields by a role or a key's grant, and not as the person or
 * through a relationship to them that shows that field's class ({@see VisibilityClass::seenThrough()}),
 * is opening another person's record, and that reading is recorded in the audit trail as a sensitive
 * read (AUD-2). A person reading their own record never is.
 *
 * A caller names in `include` what to give beside the record (API-25, R577, R579): a person's messages,
 * their agreements and the people they look like, each the first page of its own list, which goes on
 * from the page's `nextCursor`. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it. A call with
 * includes is one call against the limit, and the reading it records names the includes given. Without
 * `include` the person alone is answered, at the read's own cost.
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  SensitiveReads  $readings  Whether the reading is recorded, and records it.
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private PersonViews $views,
        private SensitiveReads $readings,
        private PermissionAnswer $permissions,
        private IncludeReader $includes,
    ) {}

    /**
     * The person.
     *
     * @param  ReadPersonRequest  $request  The includes named, and the caller.
     * @param  PersonRecord  $personId  The person the path named.
     */
    public function __invoke(ReadPersonRequest $request, PersonRecord $personId): Person
    {
        $caller = Caller::of($request);
        $id = $personId->publicId();
        $included = $request->sentInclude() ? $this->includes->read($caller, $personId, $id, $request->includes()) : null;
        // The view is built first: building it notes each course a listed field was reached through, which the reading then names.
        $view = $this->views->of($personId, $caller);
        $this->readings->record($caller, $personId, $this->permissions->visibleClasses($caller, $id), $included?->givenNames() ?? []);

        return Person::of($view, $included);
    }
}
