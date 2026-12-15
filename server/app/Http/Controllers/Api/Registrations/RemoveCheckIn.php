<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Registrations\CheckIn;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a check-in, which a second tap on a name does (docs/design.md EVT-9): the person is no longer
 * checked in, and their mark of completion is cleared. Once
 * attendance is submitted only an admin who manages events removes one.
 */
final readonly class RemoveCheckIn
{
    /**
     * @param  CheckIns  $checkIns  Removes it.
     * @param  RosterAuthorization  $authorization  Whether the caller is given the person, and manages events.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  CheckIn  $checkInId  The check-in the path names.
     * @return Refusal|null Nothing, or a refusal: `permissionMissing` for a person the caller is not given;
     *                      `attendanceSubmitted`.
     */
    public function __invoke(Request $request, CheckIn $checkInId): ?Refusal
    {
        $session = $this->checkIns->sessionOf($checkInId);
        $withheld = $this->authorization->withheld($request, $session, $this->checkIns->registrationOf($checkInId));
        if ($withheld !== null) {
            return $withheld;
        }
        $removed = $this->checkIns->remove($checkInId, $this->authorization->manages(Caller::of($request), $session));

        return $removed instanceof Refusal ? $removed : null;
    }
}
