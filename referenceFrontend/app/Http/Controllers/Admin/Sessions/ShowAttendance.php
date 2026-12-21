<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\RosterTypeList;
use App\ApiClient\Session;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Sessions\SessionChoices;
use App\Services\Portal\TeachingSessions;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Portal\TeachingWalkIns;
use App\Services\Sessions\EarlyCheckIns;
use App\Services\Sessions\RosterActions;
use App\Services\Sessions\RosterReader;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Sessions\GuestWords;
use App\Support\Sessions\RosterLine;
use App\Support\Sessions\RosterTypeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/sessions/{sessionId}/attendance`: a session's roster on
 * the admin's side, where an admin takes its attendance (docs/design.md EVT-9, EVT-10, POR-12). The session
 * as its read answers an admin who reads every session (`readSession`), so a draft or a private session has the page
 * too: its title, with the way back to its page, and under it, for a class whose instructors use another
 * roster type than the standard roster, the line that says which ({@see self::rosterLine()}); then
 * When, Where, Registered and Checked in. Then the roster
 * ({@see RosterReader}), each person a row of the kit with its one button, Check in, or Mark completed once
 * they are here, and More, the person's sheet ({@see ShowAttendancePerson}) with No-show, Late, Left
 * early, the guests and each Undo; each a form that
 * posts to a route of this page ({@see AttendanceMarks}) and comes back to it. Each acts in
 * place (public/assets/parts.js), by the parts the teaching card names and this page draws too
 * ({@see ShowTeachingCard::ROSTER}), so the row and the sheet are one. A refusal of one is shown beside
 * it, in the server's words ({@see ShowTeachingCard::refusals()}); a check-in answered as too early opens the kit's confirm box
 * with the server's words and one button that sends it again confirmed ({@see EarlyCheckIns}). Under the roster, Submit attendance, behind a box that counts
 * what is about to be submitted and says where a walk-in is still paying; reading the session's walk-in codes
 * for that costs the page one call, made only where Submit is drawn and can be pressed.
 *
 * While the session is not canceled and its attendance not submitted, a person waiting to sign has
 * Show code to sign on their row, under the line of where their newest link went, and Email the link on
 * their sheet, each drawn disabled where the admin may not take the attendance; Show code opens the page of the
 * person's code to sign ({@see ShowAttendanceSigningCode}) in the kit's modal, where public/assets/portal/walkIn.js,
 * which this page loads, draws it ({@see TeachingSignatureRequests}). Reading the session's signature
 * requests costs the page one call, made only where someone waits.
 *
 * Whether the admin may take the attendance is the server's answer (`mayTakeAttendance`). Once it is
 * submitted the page says "Attendance submitted" with the moment and offers no Submit; the rows' marks are
 * then changed only by an admin who may manage sessions (`changeSession`, the permission the server asks of every
 * mark then, an instructor's included). Each row draws its Check in and More for everyone the page is drawn
 * for, and where the admin may not take the attendance, or may not change it once submitted, the button is
 * drawn disabled with the kit's sentence and the sheet More opens draws its acts so (docs/design.md D312).
 * Under it, where the admin may read them and the class is timed, the Class time card ({@see SessionTimeCard});
 * Submit is drawn only where attendance can be submitted now, once the session has started, and is
 * drawn disabled where the server says the admin may not submit it (`maySubmitAttendance`); for a timed class it reads
 * Submit attendance and end class, since submitting ends it.
 */
final readonly class ShowAttendance
{
    /** The page's title where the session cannot be read. */
    public const string TITLE = 'Take attendance';

    /** The parts Submit attendance redraws: the whole page but the Class time card, the facts first, since a submitted roster offers nothing more to press. */
    public const string WHOLE = 'cardFacts cardEarly cardRoster cardBar';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterReader  $roster  The roster.
     * @param  SessionTimeCard  $classTime  The Class time card.
     * @param  AdminResponses  $responses  The page when the session cannot be read.
     * @param  CurrentPerson  $person  Whether the admin may manage sessions.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key each form that makes something carries.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Factory  $views  Blade.
     * @param  TeachingWalkIns  $walkIns  How many walk-ins are still paying.
     * @param  SessionStore  $sessionStore  What the last form left.
     * @param  TeachingSignatureRequests  $signing  The signature requests of the people waiting to sign.
     * @param  SessionChoices  $choices  The roster types, for the name of the class's.
     */
    public function __construct(
        private ApiPool $pool,
        private RosterReader $roster,
        private SessionTimeCard $classTime,
        private AdminResponses $responses,
        private CurrentPerson $person,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
        private TeachingWalkIns $walkIns,
        private SessionStore $sessionStore,
        private TeachingSignatureRequests $signing,
        private SessionChoices $choices,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  string  $sessionId  The session.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $managed = $this->pool->readSession($sessionId)->answer();
        if ($managed instanceof Refusal) {
            return $this->responses->refusedPage($managed, 'readSession', self::TITLE);
        }
        $session = $managed;
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        // What the roster's line reads is asked with the page's next reads.
        $rosterAsked = $this->askRosterLine($session);
        $relationships = Relationships::toSession($session, $this->person->id());
        $linesAsked = $this->roster->ask($sessionId);
        $timesAsked = $this->classTime->ask($session->id, $relationships);
        $lines = $this->roster->lines($sessionId, $linesAsked);
        $submitted = $session->attendanceSubmittedAt;
        $permitted = $managed->mayTakeAttendance === true && ($submitted === null || $this->person->mayCall('changeSession'));
        $classTime = $this->classTime->of($session->id, $relationships, $timesAsked);
        $this->signing->dropRunOut();
        $signing = is_array($lines) && $submitted === null && $session->cancellation === null ? $this->signing->of(
            $session, $lines,
            fn (string $registrationId, ?string $documentId): string => $this->urls->route('admin.sessions.attendance.signingCode', ['sessionId' => $session->id, 'registrationId' => $registrationId, ...($documentId === null ? [] : [TeachingSignatureRequests::DOCUMENT => $documentId])]),
            $managed->mayTakeAttendance === true,
        ) : null;

        $faults = FormFaults::fromSession($this->sessionStore);
        $early = EarlyCheckIns::box($faults, fn (string $form): ?array => str_starts_with($form, RosterActions::form('checkIn', '')) ? [
            'action' => $this->urls->route('admin.sessions.attendance.checkIn', ['sessionId' => $session->id, 'registrationId' => substr($form, strlen(RosterActions::form('checkIn', '')))]),
            'method' => 'post', 'confirm' => 'Check in', 'key' => $this->keys->forForm($request, $form),
        ] : null);

        return new Response($this->views->make('admin.sessions.attendance', [
            'session' => $session,
            'facts' => self::getDetails($session, $zone),
            'rows' => is_array($lines) ? array_map(fn (RosterLine $line): array => $this->row($request, $session, $line, $signing['rows'][$line->checkInId ?? ''] ?? null), $lines) : [],
            'signing' => $signing,
            'rosterRefused' => is_array($lines) ? null : $lines,
            'permitted' => $permitted,
            'submitted' => $submitted,
            'submit' => is_array($lines) && RosterActions::submittable($session, $now) ? $this->submit($request, $session, $lines, $classTime !== null && $classTime['refused'] === null, $managed->mayTakeAttendance === true) : null,
            'back' => $this->urls->route('admin.sessions.show', ['sessionId' => $session->id]),
            'classTime' => $classTime,
            'early' => $early,
            'refused' => ShowTeachingCard::refusals($faults, $early !== null),
            'rosterLine' => $this->rosterLine($session, $rosterAsked),
        ])->render());
    }

    /**
     * The line under the title that says which roster type the class's instructors use, where it is not
     * the standard roster this page is: "Its instructors use Onboarding.", by the name listRosterTypes
     * gives; or, where the class's program keeps a type that is not declared, so that its classes fall
     * back to the standard roster, the sentence that says so. The type in force is the session's; whether
     * the program's type is declared is the program's, read only for a class on the standard roster, since
     * a type in force other than it is always declared. Where a read is refused, or the server gives no
     * type in force, no line is drawn: the page is the standard roster whatever the type.
     *
     * @param  Session  $session  The session.
     * @param  PendingCall<RosterTypeList>|PendingCall<Program>|null  $asked  What it reads, asked ({@see askRosterLine()}).
     * @return ?string Null for no line.
     */
    private function rosterLine(Session $session, ?PendingCall $asked): ?string
    {
        if ($asked === null || $session->rosterType === null) {
            return null;
        }
        if ($session->rosterType !== RosterTypeWords::STANDARD) {
            /** @var PendingCall<RosterTypeList> $asked */
            $name = RosterTypeWords::name($session->rosterType, $this->choices->rosterTypes($asked));

            return $name === null ? null : RosterTypeWords::inForce($name);
        }
        /** @var PendingCall<Program> $asked */
        $program = $asked->answer();

        return $program instanceof Refusal || $program->rosterTypeDeclared !== false || $program->rosterType === null ? null : RosterTypeWords::notInstalled($program->rosterType);
    }

    /**
     * Ask, in the request's pool, what the line of the session's roster type reads: the roster types where the
     * session's class keeps another than the standard roster, its program where it keeps the standard one.
     *
     * @param  Session  $session  The session.
     * @return PendingCall<RosterTypeList>|PendingCall<Program>|null Null where no line is drawn.
     */
    private function askRosterLine(Session $session): ?PendingCall
    {
        if ($session->rosterType === null) {
            return null;
        }

        return $session->rosterType !== RosterTypeWords::STANDARD ? $this->pool->listRosterTypes() : $this->pool->readProgram($session->program->id);
    }

    /**
     * The session's facts: when it is, where, how many are registered, and how many are checked in, each
     * where the server says, with the guests apart for a session that
     * brings any ({@see GuestWords}).
     *
     * @param  Session  $session  The session.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function getDetails(Session $session, \DateTimeZone $zone): array
    {
        $starts = $session->startsAt->setTimezone($zone);
        $details = [['label' => 'When', 'value' => [$starts->format('D j F'), $starts->format('g:i a').' to '.$session->endsAt->setTimezone($zone)->format('g:i a')]]];
        $where = TeachingSessions::where($session);
        if ($where !== null && $where !== '') {
            $details[] = ['label' => 'Where', 'value' => $where];
        }
        $guests = $session->registeredGuestCount;
        if ($session->registeredCount !== null) {
            $details[] = ['label' => 'Registered', 'value' => GuestWords::formatDetail($session->registeredCount, GuestWords::apart($guests, $guests))];
        }
        if ($session->checkedInCount !== null) {
            $details[] = ['label' => 'Checked in', 'value' => GuestWords::formatDetail($session->checkedInCount, GuestWords::apart($guests, $session->guestsCheckedInCount))];
        }

        return $details;
    }

    /**
     * What one row of the kit's roster is given: the person's marks, Check in with its key, Mark completed,
     * and More. Where the program grants more than one certification, Mark completed opens the form that
     * names which were earned, and a row marked completed names those earned where they are fewer than it
     * grants.
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  Session  $session  The session.
     * @param  RosterLine  $line  The person.
     * @param  ?array{href: string, permitted: bool, sent: ?string, documents: list<array{documentId: string, title: string, href: string}>}  $signing  Show code to sign and the line of the newest link, for a person waiting to sign; null for none.
     * @return array<string, mixed>
     */
    private function row(Request $request, Session $session, RosterLine $line, ?array $signing): array
    {
        $at = ['sessionId' => $session->id, 'registrationId' => $line->registrationId];
        $granted = $session->grantedCertifications ?? [];

        return [
            'line' => $line,
            'photo' => $line->photo,
            'photoHref' => $line->photo === null ? null : $this->urls->route('admin.sessions.attendance.photo', $at),
            'checkIn' => $line->checkedInAt === null && ! $line->waiting() ? $this->urls->route('admin.sessions.attendance.checkIn', $at) : null,
            'completion' => $this->urls->route('admin.sessions.attendance.completion', $at),
            'completionForm' => count($granted) > 1 && ! $line->completed ? $this->urls->route('admin.sessions.attendance.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'more' => $this->urls->route('admin.sessions.attendance.person', $at),
            'messagesHref' => $this->urls->route('admin.sessions.attendance.messages', $at),
            'unread' => $line->unreadMessageCount ?? 0,
            'signing' => $signing,
            'sent' => $signing['sent'] ?? null,
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, and the line that says where a walk-in is still paying, read from the
     * session's walk-in codes. For an admin the server says may not take the attendance, the button is
     * drawn disabled, so neither the key nor the walk-in codes are read.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  Session  $session  The session.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, as the Class time card's entries show, so submitting also ends it.
     * @param  bool  $permitted  Whether the server says the admin may take the attendance.
     * @return array{action: string, key: string, etag: string, label: string, words: string, paying: ?string} Submit, with the session's version tag as this page read it.
     */
    private function submit(Request $request, Session $session, array $lines, bool $timed, bool $permitted): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('admin.sessions.attendance.submit', ['sessionId' => $session->id]),
            'key' => $permitted ? $this->keys->forForm($request, RosterActions::SUBMIT_FORM) : '',
            'etag' => RecordTags::forForm($request, RosterActions::SUBMIT_FORM, $session->etag),
            'words' => RosterActions::counts($lines),
            'paying' => $permitted ? RosterActions::stillPaying($this->walkIns->payingAt($session->id)) : null,
        ];
    }
}
