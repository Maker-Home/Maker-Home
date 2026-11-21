<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Events\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}/completion`:
 * Mark completed on an event's roster on the admin's side where its course grants more than one
 * certification (docs/design.md EVT-10, CERT-3): which of them the person earned, every one ticked to
 * start with ({@see RosterCompletion}). It is sent to {@see AttendanceMarks::complete()}. The event is
 * read as the roster reads it (`readEvent`).
 */
final readonly class ShowAttendanceCompletion
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterCompletion  $completion  The form.
     * @param  AdminAnswers  $answers  The page when the event cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private ApiClient $api,
        private RosterCompletion $completion,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the event.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, RosterCompletion::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $managed = $this->api->readEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readEvent', RosterCompletion::TITLE);
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->completion->page(
            $request,
            $managed,
            $eventRegistrationId,
            $this->urls->route('admin.events.attendance.completion', $at),
            $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'layouts.admin',
        );
    }
}
