<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Course;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RosterTypeList;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\EarlyCheckIns;
use App\Services\Events\RosterActions;
use App\Services\Events\RosterReader;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Events\GuestWords;
use App\Support\Events\MeetingChoice;
use App\Support\Events\RosterLine;
use App\Support\Events\RosterTypeWords;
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
 * as its read answers an admin who reads every event (`readEvent`), so a draft or a private event has the page
 * too: its title, with the way back to its page, and under it, for a class whose instructors use another
 * roster type than the standard roster, the line that says which ({@see self::rosterLine()}); then
 * When, Where, Registered and Checked in. For an event of several meetings, the meetings as a choice by
 * date, chosen as the instructor's roster chooses ({@see MeetingChoice}). Then the roster
 * ({@see RosterReader}), each person a row of the kit with its one button, Check in, or Mark completed once
 * they are here, and More, the person's sheet ({@see ShowAttendancePerson}) with No-show, Late, Left
 * early, the guests and each Undo; each a form that
 * posts to a route of this page ({@see AttendanceMarks}) and comes back to the same meeting. Each acts in
 * place (public/assets/parts.js), by the parts the teaching card names and this page draws too
 * ({@see ShowTeachingCard::ROSTER}), so the row and the sheet are one. A refusal of one is shown beside
 * it, in the server's words ({@see ShowTeachingCard::refusals()}); a check-in answered as too early opens the kit's confirm box
 * with the server's words and one button that sends it again confirmed ({@see EarlyCheckIns}). Under the roster, Submit attendance, behind a box that counts
 * what is about to be submitted and says where a walk-in is still paying; reading the event's walk-in codes
 * for that costs the page one call, made only where Submit is drawn and can be pressed.
 *
 * While the event is not canceled and its attendance not submitted, a person waiting to sign has
 * Show code to sign on their row, under the line of where their newest link went, and Email the link on
 * their sheet, each drawn disabled where the admin may not take the attendance; the code panel of the code
 * this browser made last stands above the roster and public/assets/portal/walkIn.js draws it
 * ({@see TeachingSignatureRequests}). Reading the event's signature
 * requests costs the page one call, made only where someone waits or a code is kept.
 *
 * Whether the admin may take the attendance is the server's answer (`mayTakeAttendance`). Once it is
 * submitted the page says "Attendance submitted" with the moment and offers no Submit; the rows' marks are
 * then changed only by an admin who may manage events (`changeEvent`, the permission the server asks of every
 * mark then, an instructor's included). Each row draws its Check in and More for everyone the page is drawn
 * for, and where the admin may not take the attendance, or may not change it once submitted, the button is
 * drawn disabled with the kit's sentence and the sheet More opens draws its acts so (docs/design.md D312).
 * Under it, where the admin may read them and the class is timed, the Class time card ({@see ClassTimeCard});
 * Submit is drawn only where attendance can be submitted now, once the last meeting has started, and is
 * drawn disabled where the server says the admin may not submit it (`maySubmitAttendance`); for a timed class it reads
 * Submit attendance and end class, since submitting ends it.
 */
final readonly class ShowAttendance
{
    /** The page's title where the event cannot be read. */
    public const string TITLE = 'Take attendance';

    /** The parts Submit attendance redraws: the whole page but the Class time card, the facts first, since a submitted roster offers nothing more to press. */
    public const string WHOLE = 'cardFacts cardEarly cardCodes cardRoster cardSubmit';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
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
     * @param  TeachingSignatureRequests  $signing  The signature requests of the people waiting to sign.
     * @param  EventChoices  $choices  The roster types, for the name of the class's.
     */
    public function __construct(
        private ApiPool $pool,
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
        private TeachingSignatureRequests $signing,
        private EventChoices $choices,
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
        $unopened = $this->answers->unlessRoleGives('readEventNeighbors', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $managed = $this->pool->readEvent($eventId)->answer();
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readEvent', self::TITLE);
        }
        $event = $managed;
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $meeting = MeetingChoice::chosen($event->meetings, $meetingId, $now, $zone);
        if ($meeting === null && $meetingId !== null) {
            throw new NotFoundHttpException('The event has no such meeting.');
        }
        // What the roster's line reads is asked with the page's next reads.
        $rosterAsked = $this->askRosterLine($event);
        $lines = $meeting === null ? [] : $this->roster->lines($eventId, $meeting->id);
        $submitted = $event->attendanceSubmittedAt;
        $permitted = $managed->mayTakeAttendance === true && ($submitted === null || $this->person->mayCall('changeEvent'));
        $classTime = $this->classTime->of($event->id, Relationships::toEvent($event, $this->person->id()));
        $this->signing->dropRunOut();
        $signing = is_array($lines) && $meeting !== null && $submitted === null && $event->cancellation === null ? $this->signing->of(
            $request, $event, $lines,
            fn (string $registrationId, string $checkInId): string => $this->urls->route('admin.events.attendance.signatureRequests', ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => $registrationId, 'eventCheckInId' => $checkInId]),
            $this->urls->route('admin.events.attendance.signingCode.close', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            $managed->mayTakeAttendance === true,
        ) : null;

        $faults = FormFaults::fromSession($this->session);
        $early = $meeting === null ? null : EarlyCheckIns::box($faults, fn (string $form): ?array => str_starts_with($form, RosterActions::form('checkIn', '')) ? [
            'action' => $this->urls->route('admin.events.attendance.checkIn', ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => substr($form, strlen(RosterActions::form('checkIn', '')))]),
            'method' => 'post', 'confirm' => 'Check in', 'key' => $this->keys->forForm($request, $form),
        ] : null);

        return new Response($this->views->make('admin.events.attendance', [
            'event' => $event,
            'facts' => self::facts($event, $meeting, $zone),
            'meetings' => $meeting === null ? [] : $this->meetingChoices($event, $meeting, $zone),
            'rows' => is_array($lines) && $meeting !== null ? array_map(fn (RosterLine $line): array => $this->row($request, $event, $meeting, $line, $signing['rows'][$line->checkInId ?? ''] ?? null), $lines) : [],
            'signing' => $signing,
            'rosterRefused' => is_array($lines) ? null : $lines,
            'permitted' => $permitted,
            'submitted' => $submitted,
            'submit' => is_array($lines) && RosterActions::submittable($event, $now) && $meeting !== null ? $this->submit($request, $event, $meeting, $lines, $classTime !== null && $classTime['refused'] === null, $managed->mayTakeAttendance === true) : null,
            'back' => $this->urls->route('admin.events.show', ['eventId' => $event->id]),
            'classTime' => $classTime,
            'early' => $early,
            'refused' => ShowTeachingCard::refusals($faults, $early !== null),
            'rosterLine' => $this->rosterLine($event, $rosterAsked),
        ])->render());
    }

    /**
     * The line under the title that says which roster type the class's instructors use, where it is not
     * the standard roster this page is: "Its instructors use Onboarding.", by the name listRosterTypes
     * gives; or, where the class's course keeps a type that is not declared, so that its classes fall
     * back to the standard roster, the sentence that says so. The type in force is the event's; whether
     * the course's type is declared is the course's, read only for a class on the standard roster, since
     * a type in force other than it is always declared. Where a read is refused, or the server gives no
     * type in force, no line is drawn: the page is the standard roster whatever the type.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  PendingCall<RosterTypeList>|PendingCall<Course>|null  $asked  What it reads, asked ({@see askRosterLine()}).
     * @return ?string Null for no line.
     */
    private function rosterLine(CalendarEvent $event, ?PendingCall $asked): ?string
    {
        if ($asked === null || $event->rosterType === null) {
            return null;
        }
        if ($event->rosterType !== RosterTypeWords::STANDARD) {
            /** @var PendingCall<RosterTypeList> $asked */
            $name = RosterTypeWords::name($event->rosterType, $this->choices->rosterTypes($asked));

            return $name === null ? null : RosterTypeWords::inForce($name);
        }
        /** @var PendingCall<Course> $asked */
        $course = $asked->answer();

        return $course instanceof Refusal || $course->rosterTypeDeclared ? null : RosterTypeWords::notInstalled($course->rosterType);
    }

    /**
     * Ask, in the request's pool, what the line of the event's roster type reads: the roster types where the
     * event's class keeps another than the standard roster, its course where it keeps the standard one.
     *
     * @param  CalendarEvent  $event  The event.
     * @return PendingCall<RosterTypeList>|PendingCall<Course>|null Null where no line is drawn.
     */
    private function askRosterLine(CalendarEvent $event): ?PendingCall
    {
        if ($event->course === null || $event->rosterType === null) {
            return null;
        }

        return $event->rosterType !== RosterTypeWords::STANDARD ? $this->pool->listRosterTypes() : $this->pool->readCourse($event->course->id);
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
     * What one row of the kit's roster is given: the person's marks, Check in with its key, Mark completed,
     * and More. Where the course grants more than one certification, Mark completed opens the form that
     * names which were earned, and a row marked completed names those earned where they are fewer than it
     * grants.
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  CalendarEvent  $event  The event.
     * @param  CalendarMeeting  $meeting  The meeting chosen.
     * @param  RosterLine  $line  The person.
     * @param  ?array{action: string, key: string, permitted: bool, sent: ?string}  $signing  Show code to sign and the line of the newest link, for a person waiting to sign; null for none.
     * @return array<string, mixed>
     */
    private function row(Request $request, CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line, ?array $signing): array
    {
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => $line->registrationId];
        $granted = $event->grantedCertifications ?? [];

        return [
            'line' => $line,
            'photo' => $line->hasPhoto ? $this->urls->route('admin.events.attendance.photo', ['eventId' => $event->id, 'eventRegistrationId' => $line->registrationId]) : null,
            'checkIn' => $line->checkedInAt === null && ! $line->waiting() ? $this->urls->route('admin.events.attendance.checkIn', $at) : null,
            'completion' => $this->urls->route('admin.events.attendance.completion', $at),
            'completionForm' => count($granted) > 1 && ! $line->completed ? $this->urls->route('admin.events.attendance.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'more' => $this->urls->route('admin.events.attendance.person', $at),
            'signing' => $signing,
            'sent' => $signing['sent'] ?? null,
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, and the line that says where a walk-in is still paying, read from the
     * event's walk-in codes. For an admin the server says may not take the attendance, the button is
     * drawn disabled, so neither the key nor the walk-in codes are read.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  CalendarEvent  $event  The event.
     * @param  CalendarMeeting  $meeting  The meeting chosen, which the browser comes back to.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, as the Class time card's entries show, so submitting also ends it.
     * @param  bool  $permitted  Whether the server says the admin may take the attendance.
     * @return array{action: string, key: string, etag: string, label: string, words: string, paying: ?string} Submit, with the event's version tag as this page read it.
     */
    private function submit(Request $request, CalendarEvent $event, CalendarMeeting $meeting, array $lines, bool $timed, bool $permitted): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('admin.events.attendance.submit', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'key' => $permitted ? $this->keys->forForm($request, RosterActions::SUBMIT_FORM) : '',
            'etag' => RecordTags::forForm($request, RosterActions::SUBMIT_FORM, $event->etag),
            'words' => RosterActions::counts($lines),
            'paying' => $permitted ? RosterActions::stillPaying($this->walkIns->payingAt($event->id)) : null,
        ];
    }
}
