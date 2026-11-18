<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\RosterIdentityCheck;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}/identityCheck`,
 * and `/orientationPhoto` beside it: Check ID and Photo on an event's roster on the admin's side
 * (docs/design.md CERT-15, MEM-18), the one form's page ({@see RosterIdentityCheck}), sent to
 * {@see AttendanceMarks::checkIdentity()} or {@see AttendanceMarks::setOrientationPhoto()}. The event is
 * read as the roster reads it (`readManagedEvent`).
 */
final readonly class ShowAttendanceIdentityCheck
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterIdentityCheck  $form  The form.
     * @param  AdminAnswers  $answers  The page when the event cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     * @param  CurrentPerson  $person  Whether the admin may replace an orientation photo.
     */
    public function __construct(
        private ApiClient $api,
        private RosterIdentityCheck $form,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private CurrentPerson $person,
    ) {}

    /**
     * Check ID.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the event, or an event with no ID check step.
     */
    public function check(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        return $this->page($request, $eventId, $meetingId, $eventRegistrationId, false);
    }

    /**
     * Photo: the form with the photo alone.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the event, or an event with no ID check step.
     */
    public function photo(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        return $this->page($request, $eventId, $meetingId, $eventRegistrationId, true);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  bool  $photoAlone  Whether it is Photo.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the event, or an event with no ID check step.
     */
    private function page(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, bool $photoAlone): Response
    {
        $managed = $this->api->readManagedEvent($eventId);
        $title = $photoAlone ? RosterIdentityCheck::PHOTO_TITLE : RosterIdentityCheck::CHECK_TITLE;
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readManagedEvent', $title);
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->form->page(
            $request,
            $managed->event,
            $eventRegistrationId,
            $photoAlone,
            $this->urls->route($photoAlone ? 'admin.events.attendance.orientationPhoto' : 'admin.events.attendance.identityCheck', $at),
            $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'layouts.admin',
            $this->person->holds(PermissionKey::MembersOrientationPhotoSet),
        );
    }
}
