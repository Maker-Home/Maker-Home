<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Http\Requests\InstructorApplications\DeclineInstructorApplicationRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\InstructorApplications\InstructorApplication as InstructorApplicationRecord;
use App\Services\InstructorApplications\InstructorApplicationResources;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline an instructor application (docs/design.md EVT-41): an admin who decides applications declines
 * one from the tab Applications with a reason, and the person is told why. An integration key given the
 * permission declines one, and the application records the key as who ended it (API-22); until the
 * migration that keeps it has run, a key is refused as unavailable.
 */
final readonly class DeclineInstructorApplication
{
    /**
     * @param  InstructorApplications  $applications  Declines it.
     * @param  InstructorApplicationResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who declines it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the application keeps the key yet.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineInstructorApplicationRequest  $request  Why.
     * @param  InstructorApplicationRecord  $instructorApplicationId  The application the path names.
     * @return InstructorApplication|Refusal A refusal: `applicationEnded` for an application ended
     *                                       already; `unavailable` for a key while the update that keeps
     *                                       it has not run.
     */
    public function __invoke(DeclineInstructorApplicationRequest $request, InstructorApplicationRecord $instructorApplicationId): InstructorApplication|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'decline instructor applications', ['instructor_applications.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declined = $this->applications->decline($instructorApplicationId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->resources->of([$declined])[0];
    }
}
