<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Http\Requests\InstructorApplications\ListInstructorApplicationsRequest;
use App\Http\Resources\InstructorApplications\InstructorApplicationList;
use App\Services\InstructorApplications\InstructorApplicationLists;
use App\Support\Refusal;

/**
 * List every instructor application (docs/design.md EVT-41), newest first: the admins' tab Applications,
 * for those who run events. A program named by none on record lists nothing.
 */
final readonly class ListInstructorApplications
{
    /**
     * @param  InstructorApplicationLists  $lists  The page.
     */
    public function __construct(private InstructorApplicationLists $lists) {}

    /**
     * One page of the applications.
     *
     * @param  ListInstructorApplicationsRequest  $request  The filters and the page.
     * @return InstructorApplicationList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListInstructorApplicationsRequest $request): InstructorApplicationList|Refusal
    {
        return $this->lists->page(null, $request->programId(), $request->status(), $request->page());
    }
}
