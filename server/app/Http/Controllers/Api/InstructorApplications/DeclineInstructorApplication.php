<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\InstructorApplications\DeclineInstructorApplicationRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\InstructorApplications\InstructorApplication as InstructorApplicationRecord;
use App\Services\InstructorApplications\InstructorApplicationAnswers;
use App\Services\InstructorApplications\InstructorApplications;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline an instructor application (docs/design.md EVT-41): an admin who decides applications declines
 * one from the tab Applications with a reason, and the person is told why. It is decided by a person.
 */
final readonly class DeclineInstructorApplication
{
    /**
     * @param  InstructorApplications  $applications  Declines it.
     * @param  InstructorApplicationAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who declines it.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineInstructorApplicationRequest  $request  Why.
     * @param  InstructorApplicationRecord  $instructorApplicationId  The application the path names.
     * @return InstructorApplication|Refusal A refusal with code `applicationEnded` for an application ended already.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(DeclineInstructorApplicationRequest $request, InstructorApplicationRecord $instructorApplicationId): InstructorApplication|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.instructorApplication.decide is for a person: the permission step refuses a call without one.');
        $declined = $this->applications->decline($instructorApplicationId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
