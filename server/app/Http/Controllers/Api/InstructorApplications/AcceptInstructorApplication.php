<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\InstructorApplications\AcceptInstructorApplicationRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\InstructorApplications\InstructorApplication as InstructorApplicationRecord;
use App\Services\InstructorApplications\InstructorApplicationAnswers;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Accept an instructor application (docs/design.md EVT-41, CERT-11): an admin who manages events, having
 * evaluated the person as the organization does, accepts it from the tab Applications. The person is
 * certified to teach the course, as Add an instructor certifies them, the certification made first where
 * the course names none, and is active for it at once. The person is told. It is decided by a caller who
 * also manages courses and holds what granting the certification itself asks, and it asks a recent
 * reauthentication, as any grant does. An integration key given the permissions accepts one, and the
 * application and the grant record the key as who did it (API-22); until the migrations that keep it have
 * run, a key is refused as unavailable.
 */
final readonly class AcceptInstructorApplication
{
    /**
     * @param  InstructorApplications  $applications  Accepts it.
     * @param  InstructorApplicationAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who accepts it: the caller's person, or an integration key.
     * @param  PermissionAnswer  $permissions  Whether the caller may manage courses itself.
     * @param  KeyColumns  $keyColumns  Whether the records an acceptance writes keep the key yet.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationAnswers $answers,
        private ActedByCaller $actors,
        private PermissionAnswer $permissions,
        private KeyColumns $keyColumns,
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
     *                                       `notGrantedByHand`, `requirementsNotMet`,
     *                                       `renewalMethodNotAllowed`, `ownRecord` or `permissionNotHeld`
     *                                       where the grant is refused, the application staying open;
     *                                       `unavailable` for a key while the update that keeps it has
     *                                       not run.
     */
    public function __invoke(AcceptInstructorApplicationRequest $request, InstructorApplicationRecord $instructorApplicationId): InstructorApplication|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->forOperation($caller, Permission::EventsCourseInstructorCreate);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'accept instructor applications', ['instructor_applications.ended_by_integration_key_id', 'certification_grants.granted_by_integration_key_id', 'certification_holdings.revoked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $accepted = $this->applications->accept($instructorApplicationId, $by, $caller);

        return $accepted instanceof Refusal ? $accepted : $this->answers->of([$accepted])[0];
    }
}
