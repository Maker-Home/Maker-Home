<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\RosterSheet;
use App\Services\Portal\TeachingSignatureRequests;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}`: one
 * person's sheet on an event's roster on the admin's side (docs/design.md EVT-9, EVT-10, CERT-15), which
 * More on their row opens: No-show and its Undo, Late, Left early, how many guests came and Undo check-in,
 * each a form to the route the row's marks always had ({@see AttendanceMarks}, {@see RosterSheet}); and,
 * for an event with an ID check step, Check ID while it is needed and Photo once it is done, for a person
 * with no orientation photo or for an admin who may replace one, each a page of its own. The event is read
 * as the roster reads it (`readManagedEvent`); the acts are offered as the roster offers its marks: where
 * the admin may take the attendance, and once it is submitted only to an admin who may manage events, and
 * the guests only while it is not submitted. For a person waiting on the waiver, while the event is not
 * canceled and its attendance not submitted, Email the link (`admin.events.attendance.signatureRequests`,
 * AGR-6), drawn disabled where the admin may not take the attendance.
 */
final readonly class ShowAttendancePerson
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterSheet  $sheet  The sheet.
     * @param  AdminAnswers  $answers  The page when the event cannot be read.
     * @param  CurrentPerson  $person  Whether the admin may manage events, and may replace an orientation photo.
     * @param  UrlGenerator  $urls  The roster's routes.
     * @param  IdempotencyKeys  $keys  The key Send carries.
     */
    public function __construct(
        private ApiClient $api,
        private RosterSheet $sheet,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key Send carries.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a meeting the event does not have, or a registration that is not a confirmed one of it.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $managed = $this->api->readManagedEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readManagedEvent', RosterSheet::TITLE);
        }
        $event = $managed->event;
        if (! in_array($meetingId, array_map(static fn (CalendarMeeting $meeting): string => $meeting->id, $event->meetings), true)) {
            throw new NotFoundHttpException('The event has no such meeting.');
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];
        $submitted = $event->attendanceSubmittedAt !== null;
        $editable = $managed->mayTakeAttendance === true && (! $submitted || $this->person->holds(PermissionKey::EventsEventManage));

        return $this->sheet->page($eventId, $meetingId, $eventRegistrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('admin.events.attendance.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]),
            'noShow' => $this->urls->route('admin.events.attendance.noShow', $at),
            'guestsChange' => ! $submitted,
            'links' => $this->identityLinks($line, $at),
            'email' => ! $submitted && $event->cancellation === null && $line->checkInId !== null ? [
                'action' => $this->urls->route('admin.events.attendance.signatureRequests', [...$at, 'eventCheckInId' => $line->checkInId]),
                'key' => $this->keys->forForm($request, TeachingSignatureRequests::emailForm($eventRegistrationId)),
                'permitted' => $managed->mayTakeAttendance === true,
            ] : null,
        ], $editable, $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]), 'layouts.admin');
    }

    /**
     * Check ID while the person's ID check step is needed, and Photo once it is done, where they have no
     * orientation photo or the admin may replace one.
     *
     * @param  RosterLine  $line  The person.
     * @param  array{eventId: string, meetingId: string, eventRegistrationId: string}  $at  The registration's address.
     * @return list<array{words: string, href: string, testid: string}>
     */
    private function identityLinks(RosterLine $line, array $at): array
    {
        if ($line->identityChecked === false) {
            return [['words' => 'Check ID', 'href' => $this->urls->route('admin.events.attendance.identityCheck.show', $at), 'testid' => 'CheckId']];
        }
        if ($line->identityChecked === true && (! $line->hasOrientationPhoto || $this->person->holds(PermissionKey::MembersOrientationPhotoSet))) {
            return [['words' => 'Photo', 'href' => $this->urls->route('admin.events.attendance.orientationPhoto.show', $at), 'testid' => 'OrientationPhoto']];
        }

        return [];
    }
}
