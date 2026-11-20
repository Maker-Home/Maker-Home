<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\SetRegistrationCompletionRequest;
use App\Http\Resources\Registrations\Registrant;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Mark a person completed (docs/design.md EVT-10, CERT-3), a tap on the roster by an instructor of the
 * class or an admin who takes attendance: a registration confirmed and checked in at a meeting, with the
 * certifications its course grants that the person earned, all of them where none is named. In a class
 * whose course grants a certification that requires an ID check, a mark is refused until the person's check
 * is on record, whatever it names (CERT-15, EVT-10), so the instructor is told at the mark. A person the
 * roster does not give the caller is answered not found before the body is read. Nobody marks
 * their own but an admin who manages events, and an integration key is refused its maker's on the same
 * terms. A grant a key's mark makes records the key (API-22); until the migration that keeps it has run,
 * a key is refused as unavailable. It takes effect when attendance is submitted; one an admin
 * who manages events sets after that takes effect at once, and grants everything earned that the person
 * does not hold. The answer is the person's row of the roster.
 */
final readonly class SetRegistrationCompletion
{
    /**
     * @param  Completions  $completions  Marks it.
     * @param  RegistrationAnswers  $answers  The roster's row.
     * @param  CheckIns  $checkIns  The event of the registration.
     * @param  RosterReach  $reach  Whether the caller manages events, and reads the roster whole.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a grant keeps the key yet.
     */
    public function __construct(
        private Completions $completions,
        private RegistrationAnswers $answers,
        private CheckIns $checkIns,
        private RosterReach $reach,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Mark it.
     *
     * @param  SetRegistrationCompletionRequest  $request  What was earned.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return Registrant|Refusal A refusal: `notFound` for a person the caller is not given;
     *                            `ownRegistration`; `attendanceSubmitted`; `registrationNotValid`;
     *                            `notCheckedIn`; `unknownReference` naming the certification;
     *                            `identityCheckNeeded` naming each certification the course grants that
     *                            requires an identity check the person does not have on record;
     *                            `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(SetRegistrationCompletionRequest $request, Registration $eventRegistrationId): Registrant|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'mark completions', ['certification_grants.granted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $event = $this->checkIns->eventOfRegistration($eventRegistrationId);
        $withheld = $this->reach->withheld($request, $event, $eventRegistrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        $marked = $this->completions->set($eventRegistrationId, $request->certificationIds(), $by, $this->reach->manages($caller, $event));

        return $marked instanceof Refusal ? $marked : $this->answers->registrants($event, [$marked], $this->reach->whole($caller), $caller)[0];
    }
}
