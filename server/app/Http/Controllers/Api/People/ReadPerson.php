<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one person (docs/design.md SEC-10, PRM-15, ADM-2): one operation for every caller. Who reaches the
 * record is the permission function's, by the caller's roles or their relationship to the person; the
 * answer carries only the fields whose visibility class the caller may see.
 */
final readonly class ReadPerson
{
    /**
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(private PersonViews $views) {}

    /**
     * The person.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  PersonRecord  $personId  The person the path named.
     */
    public function __invoke(Request $request, PersonRecord $personId): Person
    {
        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
