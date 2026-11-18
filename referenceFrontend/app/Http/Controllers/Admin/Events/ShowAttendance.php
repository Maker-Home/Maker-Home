<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\EarlyCheckIns;
use App\Services\Events\RosterActions;
use App\Services\Events\RosterReader;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\GuestWords;
use App\Support\Events\MeetingChoice;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance`, and `/meetings/{meetingId}` under it: an event's roster on
 * the admin's side, where an admin takes its attendance (docs/design.md EVT-9, EVT-10, POR-12). The event
 * as the admins' read of it answers it (`readManagedEvent`), so a draft or a private event has the page
 * too: its title, with the way back to its page, then
 * When, Where, Registered and Checked in. For an event of several meetings, the meetings as a choice by
 * date, chosen as the instructor's roster chooses ({@see MeetingChoice}). Then the roster
 * ({@see RosterReader}), each person a row of the kit with every mark and its Undo, each a form that posts
 * to a route of this page ({@see AttendanceMarks}) and comes back to the same meeting. A refusal of one is
 * shown at the top, in the server's words; a check-in answered as too early opens the kit's confirm box
 * with the server's words and one button that sends it again confirmed ({@see EarlyCheckIns}). Under the roster, Submit attendance, behind a box that counts
 * what is about to be submitted and says where a walk-in is still paying; reading the event's walk-in codes
 * for that costs the page one call, made only where Submit is drawn.
 *
 * Whether the admin may take the attendance is the server's answer (`mayTakeAttendance`). Once it is
 * submitted the page says "Attendance submitted" with the moment and offers no Submit; the rows keep their
 * controls only for an admin the API says may manage events, and are words alone for anyone else.
 * Under it, where the admin may read them and the class is timed, the Class time card ({@see ClassTimeCard});
 * Submit is drawn only where attendance can be submitted now, once the last meeting has started; for a
 * timed class it reads Submit attendance and end class, since submitting ends it.
 */
final readonly class ShowAttendance
{
    /** The page's title where the event cannot be read. */
    public const string TITLE = 'Take attendance';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterReader  $roster  The roster at the meeting.
     * @param  ClassTimeCard  $classTime  The Class time card.
     * @param  AdminAnswers  $answers  The page when the event cannot be read.
     * @param  CurrentPerson  $person  Whether the admin may manage events.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key each form that makes something carries.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Factory  $views  Blade.
     * @param  TeachingWalkIns  $walkIns  How many walk-ins are still paying.
     * @param  Session  $session  What the last form left.
     */
    public function __construct(
        private ApiClient $api,
        private RosterReader $roster,
        private ClassTimeCard $classTime,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
        private TeachingWalkIns $walkIns,
        private Session $session,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  string  $eventId  The event.
     * @param  ?string  $meetingId  The meeting chosen; null for the one on today, or else the next, or else the last.
     *
     * @throws NotFoundHttpException For a meeting the event does not have.
     */
    public function __invoke(Request $request, string $eventId, ?string $meetingId = null): Response
    {
        $managed = $this->api->readManagedEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readManagedEvent', self::TITLE);
        }
        $event = $managed->event;
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $meeting = MeetingChoice::chosen($event->meetings, $meetingId, $now, $zone);
        if ($meeting === null && $meetingId !== null) {
            throw new NotFoundHttpException('The event has no such meeting.');
        }
        $lines = $meeting === null ? [] : $this->roster->lines($eventId, $meeting->id);
        $mayTake = $managed->mayTakeAttendance === true && is_array($lines);
        $submitted = $event->attendanceSubmittedAt;
        $editable = $mayTake && ($submitted === null || $this->person->holds(PermissionKey::EventsEventManage));
        $classTime = $this->classTime->of($event->id);

        return new Response($this->views->make('admin.events.attendance', [
            'event' => $event,
            'facts' => self::facts($event, $meeting, $zone),
            'meetings' => $meeting === null ? [] : $this->meetingChoices($event, $meeting, $zone),
            'rows' => is_array($lines) && $meeting !== null ? array_map(fn (RosterLine $line): array => $this->row($request, $event, $meeting, $line), $lines) : [],
            'rosterRefused' => is_array($lines) ? null : $lines,
            'editable' => $editable,
            'camera' => $editable && $event->asksIdentityCheck === true,
            'submitted' => $submitted,
            'submit' => $mayTake && RosterActions::submittable($event, $now) && $meeting !== null ? $this->submit($request, $event, $meeting, $lines, $classTime !== null && $classTime['refused'] === null) : null,
            'back' => $this->urls->route('admin.events.show', ['eventId' => $event->id]),
            'classTime' => $classTime,
            'early' => $meeting === null ? null : EarlyCheckIns::box(FormFaults::fromSession($this->session), fn (string $form): ?array => str_starts_with($form, RosterActions::form('checkIn', '')) ? [
                'action' => $this->urls->route('admin.events.attendance.checkIn', ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => substr($form, strlen(RosterActions::form('checkIn', '')))]),
                'method' => 'post', 'confirm' => 'Check in', 'key' => $this->keys->forForm($request, $form),
            ] : null),
        ])->render());
    }

    /**
     * The event's facts: when the meeting chosen is, where, how many are registered, and how many are
     * checked in at that meeting, each where the server says, with the guests apart for an event that
     * brings any ({@see GuestWords}).
     *
     * @param  CalendarEvent  $event  The event.
     * @param  ?CalendarMeeting  $meeting  The meeting chosen; null where there is none.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function facts(CalendarEvent $event, ?CalendarMeeting $meeting, \DateTimeZone $zone): array
    {
        $facts = [];
        if ($meeting !== null) {
            $starts = $meeting->startsAt->setTimezone($zone);
            $facts[] = ['label' => 'When', 'value' => [$starts->format('D j F'), $starts->format('g:i a').' to '.$meeting->endsAt->setTimezone($zone)->format('g:i a')]];
        }
        $where = TeachingClasses::where($event);
        if ($where !== null && $where !== '') {
            $facts[] = ['label' => 'Where', 'value' => $where];
        }
        $guests = $event->registeredGuestCount;
        if ($event->registeredCount !== null) {
            $facts[] = ['label' => 'Registered', 'value' => GuestWords::fact($event->registeredCount, GuestWords::apart($guests, $guests))];
        }
        if ($meeting?->checkedInCount !== null) {
            $facts[] = ['label' => 'Checked in', 'value' => GuestWords::fact($meeting->checkedInCount, GuestWords::apart($guests, $meeting->guestsCheckedInCount))];
        }

        return $facts;
    }

    /**
     * The meetings as a choice by date, for an event of more than one.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  CalendarMeeting  $chosen  The meeting chosen.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{label: string, href: string, current: bool}>
     */
    private function meetingChoices(CalendarEvent $event, CalendarMeeting $chosen, \DateTimeZone $zone): array
    {
        if (count($event->meetings) < 2) {
            return [];
        }

        return array_map(fn (CalendarMeeting $meeting): array => [
            'label' => $meeting->startsAt->setTimezone($zone)->format('D j M'),
            'href' => $this->urls->route('admin.events.attendance.meeting', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'current' => $meeting->id === $chosen->id,
        ], MeetingChoice::ordered($event->meetings));
    }

    /**
     * What one row of the kit's roster is given: the person's marks and the address of each form. Where
     * the course grants more than one certification, Mark completed opens the form that names which were
     * earned, and a row marked completed names those earned where they are fewer than it grants. A row
     * checked in with guests changes how many came while attendance is not submitted, and a row of a class
     * with an ID check step leads to Check ID while it is needed, and to Photo once it is done, for a
     * person with no orientation photo, or for any where the admin may replace an orientation photo.
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  CalendarEvent  $event  The event.
     * @param  CalendarMeeting  $meeting  The meeting chosen.
     * @param  RosterLine  $line  The person.
     * @return array<string, mixed>
     */
    private function row(Request $request, CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line): array
    {
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => $line->registrationId];
        $granted = $event->grantedCertifications ?? [];
        $checkIn = $line->checkInId === null ? null : $this->urls->route('admin.events.attendance.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]);

        return [
            'line' => $line,
            'photo' => $line->hasPhoto ? $this->urls->route('admin.events.attendance.photo', ['eventId' => $event->id, 'eventRegistrationId' => $line->registrationId]) : null,
            'checkIn' => $checkIn ?? $this->urls->route('admin.events.attendance.checkIn', $at),
            'checkInChange' => $line->checkedInAt !== null ? $checkIn : null,
            'noShow' => $this->urls->route('admin.events.attendance.noShow', $at),
            'completion' => $this->urls->route('admin.events.attendance.completion', $at),
            'completionForm' => count($granted) > 1 && ! $line->completed ? $this->urls->route('admin.events.attendance.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'guestsChange' => $line->checkedInAt !== null && $line->guests > 0 && $event->attendanceSubmittedAt === null ? $checkIn : null,
            'identityCheck' => $line->identityChecked === false ? $this->urls->route('admin.events.attendance.identityCheck.show', $at) : null,
            'orientationPhoto' => $line->identityChecked === true && (! $line->hasOrientationPhoto || $this->person->holds(PermissionKey::MembersOrientationPhotoSet)) ? $this->urls->route('admin.events.attendance.orientationPhoto.show', $at) : null,
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, and the line that says where a walk-in is still paying, read from the
     * event's walk-in codes.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  CalendarEvent  $event  The event.
     * @param  CalendarMeeting  $meeting  The meeting chosen, which the browser comes back to.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, as the Class time card's entries show, so submitting also ends it.
     * @return array{action: string, key: string, label: string, words: string, paying: ?string}
     */
    private function submit(Request $request, CalendarEvent $event, CalendarMeeting $meeting, array $lines, bool $timed): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('admin.events.attendance.submit', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'key' => $this->keys->forForm($request, RosterActions::SUBMIT_FORM),
            'words' => RosterActions::counts($lines),
            'paying' => RosterActions::stillPaying($this->walkIns->payingAt($event->id)),
        ];
    }
}
