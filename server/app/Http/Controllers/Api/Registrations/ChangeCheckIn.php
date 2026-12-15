<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ChangeCheckInRequest;
use App\Http\Resources\Registrations\CheckIn as CheckInResource;
use App\Models\Registrations\CheckIn;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Mark a person checked in as having come late or left early, or clear either mark, or say how many of
 * their guests came (docs/design.md EVT-9), from the roster of the teacher card or the roster's page. Once attendance is submitted only an admin who
 * manages events changes a mark.
 */
final readonly class ChangeCheckIn
{
    /**
     * @param  CheckIns  $checkIns  Changes it.
     * @param  RegistrationResources  $resources  The answer.
     * @param  RosterAuthorization  $authorization  Whether the caller is given the person, and manages events.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCheckInRequest  $request  The marks to change.
     * @param  CheckIn  $checkInId  The check-in the path names.
     * @return CheckInResource|Refusal A refusal: `permissionMissing` for a person the caller is not given;
     *                                 `attendanceSubmitted`; `invalidArgument` for more guests than the
     *                                 registration brings.
     */
    public function __invoke(ChangeCheckInRequest $request, CheckIn $checkInId): CheckInResource|Refusal
    {
        $session = $this->checkIns->sessionOf($checkInId);
        $withheld = $this->authorization->withheld($request, $session, $this->checkIns->registrationOf($checkInId));
        if ($withheld !== null) {
            return $withheld;
        }
        $changed = $this->checkIns->change($checkInId, $request->late(), $request->leftEarly(), $request->guestsPresent(), $this->authorization->manages(Caller::of($request), $session));

        return $changed instanceof Refusal ? $changed : $this->resources->checkIns($session, [$changed])[0];
    }
}
