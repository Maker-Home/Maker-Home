<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\PersonRelationships;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\Audit\AuditPath;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Illuminate\Http\Request;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2, AUD-2): one operation for every caller. Who
 * reaches the record is the permission function's, by the caller's roles or their relationship to the
 * person; the answer carries only the fields whose visibility class the caller may see.
 *
 * A caller who sees any of the person's fields by a role or a key's grant, and not as the person or
 * through a relationship to them that shows that field's class ({@see VisibilityClass::seenThrough()}),
 * is opening another person's record, and that reading is recorded in the audit trail as a sensitive
 * read (AUD-2). A person reading their own record never is.
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  PersonRelationships  $relationships  How the caller is related to the person.
     * @param  AuditPath  $audit  Records the sensitive read.
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     */
    public function __construct(
        private PersonViews $views,
        private PersonRelationships $relationships,
        private AuditPath $audit,
        private PermissionAnswer $permissions,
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
        $held = array_map(
            static fn (Relationship $relationship): string => $relationship->value,
            $caller->personId === null ? [] : $this->relationships->between($caller->personId, $personId),
        );
        $id = PublicId::fromText($personId->public_id);
        $seen = $id instanceof PublicId && ! in_array(Relationship::Own->value, $held, true) ? $this->permissions->visibleClasses($caller, $id) : [];
        foreach ($seen as $class) {
            if (array_intersect(array_map(static fn (Relationship $through): string => $through->value, $class->seenThrough()), $held) === []) {
                $this->audit->recordSensitiveRead($personId);

                break;
            }
        }

        return Person::of($this->views->of($personId, $caller));
    }
}
