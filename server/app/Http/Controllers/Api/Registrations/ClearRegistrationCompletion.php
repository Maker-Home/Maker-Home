<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Registrations\Registrant;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear a person's mark, completed or Did not complete with its note, which a second tap does
 * (docs/design.md EVT-10), with what it earned. Nobody clears their own but an admin who manages events. Once attendance is submitted only an
 * admin who manages events clears one, and clearing it then
 * revokes nothing: a certification is revoked as certifications are. The answer is the person's row of
 * the roster.
 */
final readonly class ClearRegistrationCompletion
{
    /**
     * @param  Completions  $completions  Clears it.
     * @param  RegistrationResources  $resources  The roster's row.
     * @param  CheckIns  $checkIns  The session of the registration.
     * @param  RosterAuthorization  $authorization  Whether the caller manages events, and reads the roster whole.
     * @param  ActedByCaller  $actors  Who clears it: the caller's person, or an integration key.
     */
    public function __construct(
        private Completions $completions,
        private RegistrationResources $resources,
        private CheckIns $checkIns,
        private RosterAuthorization $authorization,
        private ActedByCaller $actors,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $registrationId  The registration the path names.
     * @return Registrant|Refusal A refusal: `permissionMissing` for a person the caller is not given;
     *                            `ownRegistration`; `attendanceSubmitted`.
     */
    public function __invoke(Request $request, Registration $registrationId): Registrant|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $session = $this->checkIns->sessionOfRegistration($registrationId);
        $withheld = $this->authorization->withheld($request, $session, $registrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        $cleared = $this->completions->clear($registrationId, $by, $this->authorization->manages($caller, $session));

        return $cleared instanceof Refusal ? $cleared : $this->resources->registrants($session, [$cleared], $this->authorization->whole($caller), $caller)[0];
    }
}
