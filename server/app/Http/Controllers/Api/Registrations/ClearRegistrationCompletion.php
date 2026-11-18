<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Registrations\Registrant;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Clear a person's mark of completion, which a second tap does (docs/design.md EVT-10), with what it
 * earned. Once attendance is submitted only an admin who manages events clears one, and clearing it then
 * revokes nothing: a certification is revoked as certifications are. The answer is the person's row of
 * the roster.
 */
final readonly class ClearRegistrationCompletion
{
    /**
     * @param  Completions  $completions  Clears it.
     * @param  RegistrationAnswers  $answers  The roster's row.
     * @param  CheckIns  $checkIns  The event of the registration.
     * @param  RosterReach  $reach  Whether the caller manages events, and reads the roster whole.
     */
    public function __construct(
        private Completions $completions,
        private RegistrationAnswers $answers,
        private CheckIns $checkIns,
        private RosterReach $reach,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return Registrant|Refusal A refusal: `attendanceSubmitted`.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId): Registrant|Refusal
    {
        $caller = Caller::of($request);
        $event = $this->checkIns->eventOfRegistration($eventRegistrationId);
        $cleared = $this->completions->clear($eventRegistrationId, $this->reach->manages($caller, $event));

        return $cleared instanceof Refusal ? $cleared : $this->answers->registrants($event, [$cleared], $this->reach->whole($caller))[0];
    }
}
