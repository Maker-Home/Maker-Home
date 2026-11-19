<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\InstructorApplications\AcceptInstructorApplicationRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\InstructorApplications\InstructorApplication as InstructorApplicationRecord;
use App\Services\InstructorApplications\InstructorApplicationAnswers;
use App\Services\InstructorApplications\InstructorApplications;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Accept an instructor application (docs/design.md EVT-41, CERT-11): an admin who manages events, having
 * evaluated the person as the organization does, accepts it from the tab Applications. The person is
 * certified to teach the course, as Add an instructor certifies them, the certification made first where
 * the course names none, and is active for it at once. The person is told. It is decided by a person, who
 * also manages courses and holds what granting the certification itself asks, and it asks a recent
 * reauthentication, as any grant does.
 */
final readonly class AcceptInstructorApplication
{
    /**
     * @param  InstructorApplications  $applications  Accepts it.
     * @param  InstructorApplicationAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who accepts it.
     * @param  PermissionAnswer  $permissions  Whether the caller may manage courses itself.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Accept it.
     *
     * @param  AcceptInstructorApplicationRequest  $request  Nothing more.
     * @param  InstructorApplicationRecord  $instructorApplicationId  The application the path names.
     * @return InstructorApplication|Refusal A refusal: `permissionMissing` for a caller who may not manage
     *                                       courses or grant the certification; `applicationEnded` for an
     *                                       application ended already; `unknownReference` for a course
     *                                       retired since; `notFound` for a certification deleted;
     *                                       `notGrantedByHand`, `identityCheckNeeded` or
     *                                       `renewalMethodNotAllowed` where the grant is refused.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function __invoke(AcceptInstructorApplicationRequest $request, InstructorApplicationRecord $instructorApplicationId): InstructorApplication|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->forOperation($caller, Permission::EventsCourseManage);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $signedIn = $caller->signedInPersonId();
        $by = ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.instructorApplication.decide is for a person: the permission step refuses a call without one.');
        $accepted = $this->applications->accept($instructorApplicationId, $by, $caller);

        return $accepted instanceof Refusal ? $accepted : $this->answers->of([$accepted])[0];
    }
}
