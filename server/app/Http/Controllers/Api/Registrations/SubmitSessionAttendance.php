<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Sessions\SessionReadResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Submit a session's attendance (docs/design.md EVT-10, CERT-3, POR-12), the last act of the teacher card,
 * by an instructor of the session or an admin who takes attendance, from its start. It
 * closes its attendance: each person marked completed completes it, `registration.completed` is
 * announced, and each certification they earned is granted with the session as its source, and what the
 * session's program refreshes is renewed for those who hold it, due or expired. What a grant refuses for one
 * person stops nothing else. It is refused while a person marked completed does not meet a requirement of a
 * certification the session's program grants (CERT-15), and never because a person is
 * paying for a seat with a walk-in code (EVT-40). From then only an admin who manages events changes a
 * mark. A repeat is answered as it stands and changes nothing. The answer is the session, as reading it gives it to the caller, with when its
 * attendance was submitted, even where the caller's right over the session ended with the submission.
 * An integration key given the permission submits it, and each grant it makes records the key (API-22);
 * until the migration that keeps it has run, a key is refused as unavailable.
 */
final readonly class SubmitSessionAttendance
{
    /**
     * @param  AttendanceSubmissions  $submissions  Submits it.
     * @param  SessionReadResources  $resources  The answer, as reading the session gives it to the caller.
     * @param  ActedByCaller  $actors  Who submits it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a grant keeps the key yet.
     */
    public function __construct(
        private AttendanceSubmissions $submissions,
        private SessionReadResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Submit it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Session  $sessionId  The class the path names.
     * @return SessionResource|Refusal A refusal: `sessionCanceled`; `sessionNotStarted`;
     *                                 `requirementsNotMet` naming each registration marked completed whose
     *                                 person lacks a requirement; `unavailable` for a key while
     *                                 the update that keeps it has not run.
     */
    public function __invoke(Request $request, Session $sessionId): SessionResource|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'submit attendance', ['certification_grants.granted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $submitted = $this->submissions->submit($sessionId, $by, $caller);
        if ($submitted instanceof Refusal) {
            return $submitted;
        }

        return $this->resources->of([$submitted], $caller, submitted: true)[0];
    }
}
