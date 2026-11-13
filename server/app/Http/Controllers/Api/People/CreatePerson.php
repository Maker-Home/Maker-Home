<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\PossibleDuplicates;
use App\Http\Requests\People\CreatePersonRequest;
use App\Http\Resources\People\CreatedPerson;
use App\Http\Resources\People\Person;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\People\PossibleDuplicate;

/**
 * Start a new person's record, with no sign-in (docs/design.md MEM-1, MEM-14, MEM-20). The answer warns
 * of the people already on record whom the new person looks like, and merging is an admin's choice.
 */
final readonly class CreatePerson
{
    /**
     * @param  PersonRecords  $people  Makes the person.
     * @param  PossibleDuplicates  $duplicates  Whom they look like.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonRecords $people,
        private PossibleDuplicates $duplicates,
        private PersonViews $views,
    ) {}

    /**
     * Make the person.
     *
     * @param  CreatePersonRequest  $request  The name and the details.
     */
    public function __invoke(CreatePersonRequest $request): CreatedPerson
    {
        $caller = Caller::of($request);
        $person = $this->people->create($request->newPerson());
        $alike = array_map(static fn (PossibleDuplicate $duplicate): PersonRecord => $duplicate->person, $this->duplicates->of($person));

        return new CreatedPerson(
            Person::of($this->views->of($person, $caller)),
            array_map(PersonSummary::of(...), $this->views->nameable($alike, $caller)),
        );
    }
}
