<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Http\Requests\InstructorApplications\ListInstructorApplicationsRequest;
use App\Http\Resources\InstructorApplications\InstructorApplicationList;
use App\Models\People\Person;
use App\Services\InstructorApplications\InstructorApplicationLists;
use App\Support\Refusal;

/**
 * List a person's instructor applications (docs/design.md EVT-41), newest first: the member's own on the
 * Teaching page, and a person's for an admin who runs events.
 */
final readonly class ListPersonInstructorApplications
{
    /**
     * @param  InstructorApplicationLists  $lists  The page.
     */
    public function __construct(private InstructorApplicationLists $lists) {}

    /**
     * One page of the person's applications.
     *
     * @param  ListInstructorApplicationsRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path names.
     * @return InstructorApplicationList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListInstructorApplicationsRequest $request, Person $personId): InstructorApplicationList|Refusal
    {
        return $this->lists->page($personId, $request->programId(), $request->status(), $request->page());
    }
}
