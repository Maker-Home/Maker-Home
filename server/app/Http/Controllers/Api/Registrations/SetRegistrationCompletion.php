<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Sessions\CompletionStatus;
use App\Http\Requests\Registrations\SetRegistrationCompletionRequest;
use App\Http\Resources\Registrations\Registrant;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Programs\ClassOnly;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Mark a person who came completed or Did not complete (EVT-10, CERT-3), the mark set whole by an
 * instructor of the session or an admin who takes attendance: a registration confirmed and checked in. Did
 * not complete carries a note for whoever teaches them next, and grants nothing; it asks nothing of the
 * certifications. Completed carries the certifications its program grants that the person earned, all of
 * them where none is named. A mark is refused while the person does not meet every requirement of each
 * certification the session's program grants, whatever it names (CERT-15, EVT-10), so the instructor is
 * told at the mark. A person the roster does not give the caller is refused before the body is read.
 * Nobody marks their own but an admin who manages events, and an integration key is refused its maker's on
 * the same terms. A grant a key's mark makes records the key (API-22); a key is refused `unavailable` while
 * a grant cannot keep it. It takes effect when attendance is submitted; one an admin who manages events
 * sets after that takes effect at once, and grants everything earned that the person does not hold. The
 * answer is the person's row of the roster.
 */
final readonly class SetRegistrationCompletion
{
    /**
     * @param  Completions  $completions  Marks it.
     * @param  RegistrationResources  $resources  The roster's row.
     * @param  CheckIns  $checkIns  The session of the registration.
     * @param  RosterAuthorization  $authorization  Whether the caller manages events, and reads the roster whole.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a grant can keep the key.
     */
    public function __construct(
        private Completions $completions,
        private RegistrationResources $resources,
        private CheckIns $checkIns,
        private RosterAuthorization $authorization,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Mark it.
     *
     * @param  SetRegistrationCompletionRequest  $request  The mark: completed with what was earned, or incomplete with its note.
     * @param  Registration  $registrationId  The registration the path names.
     * @return Registrant|Refusal A refusal: `permissionMissing` for a person the caller is not given;
     *                            `ownRegistration`; `attendanceSubmitted`; `registrationNotValid`;
     *                            `notCheckedIn`; for completed, `unknownReference` naming the certification and
     *                            `requirementsNotMet` naming each certification the program grants whose
     *                            requirements the person does not meet, with what is missing;
     *                            `notAClass` for a session of an event; `unavailable` for a key a grant
     *                            cannot keep.
     */
    public function __invoke(SetRegistrationCompletionRequest $request, Registration $registrationId): Registrant|Refusal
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
        $session = $this->checkIns->sessionOfRegistration($registrationId);
        $withheld = $this->authorization->withheld($request, $session, $registrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        // A session of an event grants nothing, so it takes no mark of completion (EVT-1).
        $notAClass = ClassOnly::ofSession($session);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $manages = $this->authorization->manages($caller, $session);
        $marked = $request->status() === CompletionStatus::Incomplete
            ? $this->completions->setIncomplete($registrationId, $request->note(), $by, $manages)
            : $this->completions->set($registrationId, $request->certificationIds(), $by, $manages);

        return $marked instanceof Refusal ? $marked : $this->resources->registrants($session, [$marked], $this->authorization->whole($caller), $caller)[0];
    }
}
