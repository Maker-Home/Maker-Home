<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\PersonRelationships;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\Audit\AuditPath;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2, AUD-2): one operation for every caller. Who
 * reaches the record is the permission function's, by the caller's roles or their relationship to the
 * person; the answer carries only the fields whose visibility class the caller may see.
 *
 * A caller who reaches the record by a role or a key's grant, and not as the person or through a
 * relationship to them, is opening another person's record, and that reading is recorded in the audit
 * trail as a sensitive read (AUD-2).
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  PersonRelationships  $relationships  How the caller is related to the person.
     * @param  AuditPath  $audit  Records the sensitive read.
     */
    public function __construct(
        private PersonViews $views,
        private PersonRelationships $relationships,
        private AuditPath $audit,
    ) {}

    /**
     * The person.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  PersonRecord  $personId  The person the path named.
     */
    public function __invoke(Request $request, PersonRecord $personId): Person
    {
        $caller = Caller::of($request);
        if ($caller->personId === null || $this->relationships->between($caller->personId, $personId) === []) {
            $this->audit->recordSensitiveRead($personId);
        }

        return Person::of($this->views->of($personId, $caller));
    }
}
