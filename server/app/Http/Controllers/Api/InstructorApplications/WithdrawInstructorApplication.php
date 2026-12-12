<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\InstructorApplications\WithdrawInstructorApplicationRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\InstructorApplications\InstructorApplication as InstructorApplicationRecord;
use App\Services\InstructorApplications\InstructorApplicationResources;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Withdraw an instructor application (docs/design.md EVT-41): the person who applied withdraws their own
 * from the Teaching page, and it ends as withdrawn. One ended already is answered as it stands.
 */
final readonly class WithdrawInstructorApplication
{
    /**
     * @param  InstructorApplications  $applications  Withdraws it.
     * @param  InstructorApplicationResources  $resources  The answer.
     * @param  PersonRepository  $people  Who withdraws it.
     * @param  RecordPermissions  $records  Refuses another person's application as one that does not exist.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationResources $resources,
        private PersonRepository $people,
        private RecordPermissions $records,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawInstructorApplicationRequest  $request  Nothing more.
     * @param  InstructorApplicationRecord  $instructorApplicationId  The application the path names.
     * @return InstructorApplication|Refusal A refusal with code `permissionMissing` for another person's
     *                                       application, as for an id of none.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(WithdrawInstructorApplicationRequest $request, InstructorApplicationRecord $instructorApplicationId): InstructorApplication|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.instructorApplication.mine.delete is for a person: the permission step refuses a call without one.');
        if ($instructorApplicationId->person_id !== $by->id) {
            return $this->records->asMissing($request, 'instructorApplicationId');
        }

        return $this->resources->of([$this->applications->withdraw($instructorApplicationId, $by)])[0];
    }
}
