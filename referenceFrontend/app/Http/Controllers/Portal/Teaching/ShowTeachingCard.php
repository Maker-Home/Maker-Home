<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\Refusal;
use App\Enums\ScanTone;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\ChangeRequestReader;
use App\Services\Events\EarlyCheckIns;
use App\Services\Events\RosterActions;
use App\Services\Events\RosterReader;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingTime;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\ChangeRequestWords;
use App\Support\Events\GuestWords;
use App\Support\Events\MeetingChoice;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{eventId}`, and `/meetings/{meetingId}` under it: a class's roster, on the
 * member's side, made for a phone (docs/design.md POR-12, EVT-9, EVT-10, EVT-11, AGR-6). The class as
 * the server answers it (`readEvent`): its title, then When, Where, Registered and Checked in. For a
 * class of several meetings, the meetings as a choice by date, the one on today chosen, or else the
 * next, or else the last ({@see MeetingChoice}); the check-ins, the no-shows and the count are those of
 * the meeting chosen. Then the roster ({@see RosterReader}), by name, each person a row of the kit with
 * their photo, their guests, "Waiver not signed", and Check in, No-show, Late, Left early and Mark
 * completed, each with its Undo: every one a form that posts to a route of this page and comes back to
 * the roster at the same meeting ({@see RosterActions}). A refusal of one is shown at the top, in the
 * server's words, with the roster as it stands; a check-in or Start class answered as too early opens the
 * kit's confirm box with the server's words and one button that sends it again confirmed
 * ({@see EarlyCheckIns}). Under the roster, Submit attendance, behind a box that
 * counts what is about to be submitted. Under that, Ask to move and Ask to cancel, each opening its form
 * ({@see ShowAskToMove}, {@see ShowAskToCancel}, EVT-11); where the event answers that a change by this
 * person would be made at once (`yours.mayMoveOrCancel`), they read Move and Cancel class. While a
 * request of the class waits for an admin, a notice above the roster says so, with its reason and the day
 * it was asked, read from the class's requests ({@see ChangeRequestReader}), and Withdraw behind the kit's
 * "are you sure" ({@see WithdrawChangeRequest}); the two buttons are then drawn only where they read Move
 * and Cancel class, since a change made at once withdraws the request.
 *
 * Above the scan panel, where the class's time entries give one for the person at the meeting, which they
 * do only for a timed class, a line about their own time there, with Start class until it is pressed while
 * attendance is not submitted ({@see TeachingTime}); it costs the card one call. Submit attendance is
 * drawn only where attendance can be submitted now, once the last meeting has started; for a timed class
 * it reads Submit attendance and end class, since submitting ends it. Where it is not drawn, as at a
 * meeting before the last, a timed class's line offers End class once the person has started.
 *
 * Above the roster, where the person may take attendance and the roster was read, the scan panel, drawn
 * hidden for public/assets/portal/scan.js to show where the browser can open a camera: a code read is
 * sent by the page's one scan form ({@see ScanCode}), and the panel shows the answer kept for this page
 * ({@see RosterActions::scanned()}).
 *
 * Beside Scan a code, where the person may make an event walk-in code for the class, Add a walk-in, which
 * is offered again under a scan answered that the person is not registered; under the scan panel, the
 * kit's code panel of the newest code the person made here, and above the roster the line that says how
 * many people are paying, each while attendance is not submitted ({@see TeachingWalkIns}, EVT-40). That
 * costs the card one call, and public/assets/portal/walkIn.js draws the code and reads the card again
 * while a code is open or a person pays. Each read of the card, whatever it draws, drops the secret of a
 * code kept past the moment it runs out ({@see TeachingWalkIns::dropRunOut()}). A read the script marks as
 * its own, by the header {@see self::REFRESH_HEADER}, leaves what the last press flashed (a scan's answer,
 * a refusal, the sentence that something was done, the key kept for a repeat) for the page it was flashed
 * for, as a read from the modal is told apart by its own header.
 *
 * While the person's second factor is not live the server refuses the roster, and the refusal leads
 * them to give it again, or to set one up, and back here. A class the person may no longer take
 * attendance for shows its marks in words, with no button. The page does not read itself again: the
 * roster is a list of forms, and swapping it while a person reaches for a button would lose the press.
 */
final readonly class ShowTeachingCard
{
    /** The page's title where the class cannot be read. */
    public const string TITLE = 'Teaching';

    /** The header public/assets/portal/walkIn.js reads the card again with. */
    public const string REFRESH_HEADER = 'MH-Refresh';

    /** The id of the form Add a walk-in sends. */
    public const string WALK_IN_FORM = 'walkInNewCode';

    /** What the button that opens the form asking to move the class reads. */
    public const string ASK_TO_MOVE = 'Ask to move';

    /** What the button that opens the form asking to cancel the class reads. */
    public const string ASK_TO_CANCEL = 'Ask to cancel';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RosterReader  $roster  The roster at the meeting.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key each form that makes something carries.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Store  $session  What the last form left, kept again for the next page on the script's read.
     * @param  Factory  $views  Blade.
     * @param  ChangeRequestReader  $changeRequests  The request of the class that waits.
     * @param  RosterActions  $actions  The answer to the last scan.
     * @param  TeachingTime  $time  The person's own time at the meeting.
     * @param  TeachingWalkIns  $walkIns  The event walk-in.
     */
    public function __construct(
        private ApiClient $api,
        private RosterReader $roster,
        private PortalAnswers $answers,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Store $session,
        private Factory $views,
        private ChangeRequestReader $changeRequests,
        private RosterActions $actions,
        private TeachingTime $time,
        private TeachingWalkIns $walkIns,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  string  $eventId  The class.
     * @param  ?string  $meetingId  The meeting chosen; null for the one on today, or else the next, or else the last.
     *
     * @throws NotFoundHttpException For a meeting the class does not have.
     */
    public function __invoke(Request $request, string $eventId, ?string $meetingId = null): Response
    {
        if ($request->headers->has(self::REFRESH_HEADER)) {
            $this->session->reflash();
        }
        $this->walkIns->dropRunOut();
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', self::TITLE);
        }
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $meeting = MeetingChoice::chosen($event->meetings, $meetingId, $now, $zone);
        if ($meeting === null && $meetingId !== null) {
            throw new NotFoundHttpException('The class has no such meeting.');
        }
        $submittable = RosterActions::submittable($event, $now);
        $lines = $meeting === null ? [] : $this->roster->lines($eventId, $meeting->id);
        $editable = $event->yours?->mayTakeAttendance === true;
        $time = $meeting === null ? ['timed' => false, 'line' => null] : $this->time->of($event, $meeting, $submittable);
        $walkIn = $editable && is_array($lines) && $meeting !== null && $event->attendanceSubmittedAt === null ? $this->walkIns->of($request, $event, $meeting->id) : null;
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('portal.teaching.card', [
            'event' => $event,
            'facts' => self::facts($event, $meeting, $zone),
            'meetings' => $meeting === null ? [] : $this->meetingChoices($event, $meeting, $zone),
            'rows' => is_array($lines) && $meeting !== null ? array_map(fn (RosterLine $line): array => $this->row($request, $event, $meeting, $line), $lines) : [],
            'rosterRefused' => is_array($lines) ? null : $lines,
            'editable' => $editable && is_array($lines),
            'camera' => $editable && is_array($lines) && $event->asksIdentityCheck === true,
            'submit' => $editable && $submittable && is_array($lines) && $meeting !== null ? $this->submit($request, $event, $meeting, $lines, $time['timed'], $walkIn['paying'] ?? 0) : null,
            'scan' => $editable && is_array($lines) && $meeting !== null ? $this->scan($event, $meeting, $walkIn['make'] ?? null) : null,
            'walkIn' => $walkIn,
            'time' => $time['line'],
            'faults' => $faults,
            'early' => $meeting === null ? null : $this->early($request, $faults, $eventId, $meeting->id),
            'back' => $this->urls->route('portal.teaching'),
            'pending' => $this->pending($event),
            'ask' => $this->ask($event),
        ])->render());
    }

    /**
     * The confirm box of a press answered as too early: a check-in of a row sent again with a new key, or
     * Start class; null for none. A scan too early is answered in the scan panel's own line.
     *
     * @param  Request  $request  The request, for a check-in's key.
     * @param  FormFaults  $faults  What the last form left.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the card shows.
     * @return ?array{words: string, action: string, method: string, confirm: string, key: ?string}
     */
    private function early(Request $request, FormFaults $faults, string $eventId, string $meetingId): ?array
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId];

        return EarlyCheckIns::box($faults, fn (string $form): ?array => match (true) {
            str_starts_with($form, RosterActions::form('checkIn', '')) => [
                'action' => $this->urls->route('portal.teaching.checkIn', [...$at, 'eventRegistrationId' => substr($form, strlen(RosterActions::form('checkIn', '')))]),
                'method' => 'post', 'confirm' => 'Check in', 'key' => $this->keys->forForm($request, $form),
            ],
            $form === TeachingTime::START_FORM => ['action' => $this->urls->route('portal.teaching.start', $at), 'method' => 'put', 'confirm' => 'Start class', 'key' => null],
            default => null,
        });
    }

    /**
     * The class's facts: when the meeting chosen is, where, how many are registered, and how many are
     * checked in at that meeting, each where the server says, with the guests apart for an event that
     * brings any ({@see GuestWords}). The practice class draws its own facts with it.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  ?CalendarMeeting  $meeting  The meeting chosen; null where there is none.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{label: string, value: string|list<string>}>
     */
    public static function facts(CalendarEvent $event, ?CalendarMeeting $meeting, \DateTimeZone $zone): array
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
     * The meetings as a choice by date, for a class of more than one.
     *
     * @param  CalendarEvent  $event  The class.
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
            'href' => $this->card($event->id, $meeting->id),
            'current' => $meeting->id === $chosen->id,
        ], MeetingChoice::ordered($event->meetings));
    }

    /**
     * What one row of the kit's roster is given: the person's marks and the address of each form. Where
     * the course grants more than one certification, Mark completed opens the form that names which were
     * earned, and a row marked completed names those earned where they are fewer than it grants. A row
     * checked in with guests changes how many came while attendance is not submitted, and a row of a class
     * with an ID check step leads to Check ID while it is needed, and to Photo once it is done, for a
     * person with no orientation photo, since an instructor sets an orientation photo only where there is none.
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting chosen.
     * @param  RosterLine  $line  The person.
     * @return array<string, mixed>
     */
    private function row(Request $request, CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line): array
    {
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => $line->registrationId];
        $granted = $event->grantedCertifications ?? [];
        $checkIn = $line->checkInId === null ? null : $this->urls->route('portal.teaching.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]);

        return [
            'line' => $line,
            'photo' => $line->hasPhoto ? $this->urls->route('portal.teaching.photo', ['eventId' => $event->id, 'eventRegistrationId' => $line->registrationId]) : null,
            'checkIn' => $checkIn ?? $this->urls->route('portal.teaching.checkIn', $at),
            'checkInChange' => $line->checkedInAt !== null ? $checkIn : null,
            'noShow' => $this->urls->route('portal.teaching.noShow', $at),
            'completion' => $this->urls->route('portal.teaching.completion', $at),
            'completionForm' => count($granted) > 1 && ! $line->completed ? $this->urls->route('portal.teaching.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'guestsChange' => $line->checkedInAt !== null && $line->guests > 0 && $event->attendanceSubmittedAt === null ? $checkIn : null,
            'identityCheck' => $line->identityChecked === false ? $this->urls->route('portal.teaching.identityCheck.show', $at) : null,
            'orientationPhoto' => $line->identityChecked === true && ! $line->hasOrientationPhoto ? $this->urls->route('portal.teaching.orientationPhoto.show', $at) : null,
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, and the line that says where a walk-in is still paying.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting chosen, which a refusal comes back to.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, so submitting also ends it.
     * @param  int  $paying  How many people are paying with an event walk-in code.
     * @return array{action: string, key: string, label: string, words: string, paying: ?string}
     */
    private function submit(Request $request, CalendarEvent $event, CalendarMeeting $meeting, array $lines, bool $timed, int $paying): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('portal.teaching.submit', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'key' => $this->keys->forForm($request, RosterActions::SUBMIT_FORM),
            'words' => RosterActions::counts($lines),
            'paying' => RosterActions::stillPaying($paying),
        ];
    }

    /**
     * The scan panel: where its form sends a code, the answer to the last scan, where there was one, and
     * under an answer that the person is not registered, the form Add a walk-in sends, where the person
     * may make a code; under an answer that the scan came too early, `early`, whether Check in is drawn,
     * which sends the panel's form that confirms the meeting early (EVT-9).
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting chosen.
     * @param  ?array{action: string, key: string}  $make  Add a walk-in; null where the person may make no code.
     * @return array{action: string, answer: ?string, tone: ?ScanTone, offer: ?string, early: bool}
     */
    private function scan(CalendarEvent $event, CalendarMeeting $meeting, ?array $make): array
    {
        $scanned = $this->actions->scanned();

        return [
            'action' => $this->urls->route('portal.teaching.scan', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'answer' => $scanned['answer'] ?? null,
            'tone' => $scanned['tone'] ?? null,
            'offer' => $make !== null && ($scanned['notRegistered'] ?? false) ? self::WALK_IN_FORM : null,
            'early' => $scanned['tooEarly'] ?? false,
        ];
    }

    /**
     * The two buttons under the roster, with their words: Move and Cancel class where a change by this
     * person would be made at once, and otherwise Ask to move and Ask to cancel, which are not drawn while
     * a request of the class waits.
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?array{move: string, cancel: string, moveWords: string, cancelWords: string} Null where neither is drawn.
     */
    private function ask(CalendarEvent $event): ?array
    {
        $atOnce = $event->yours?->mayMoveOrCancel === true;
        if (! $atOnce && $event->pendingChangeRequest !== null) {
            return null;
        }

        return [
            'move' => $this->urls->route('portal.teaching.changeRequests.move', ['eventId' => $event->id]),
            'cancel' => $this->urls->route('portal.teaching.changeRequests.cancel', ['eventId' => $event->id]),
            'moveWords' => $atOnce ? 'Move' : self::ASK_TO_MOVE,
            'cancelWords' => $atOnce ? 'Cancel class' : self::ASK_TO_CANCEL,
        ];
    }

    /**
     * The request of the class that waits for an admin, as its notice draws it: what was asked, the reason
     * and the day, where the class's requests can be read, and Withdraw.
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?array{words: string, reason: ?string, asked: ?string, withdraw: string} Null where none waits; the reason and the day are null where the requests cannot be read.
     */
    private function pending(CalendarEvent $event): ?array
    {
        $pending = $event->pendingChangeRequest;
        $words = $pending === null ? null : ChangeRequestWords::yours($pending->type);
        if ($pending === null || $words === null) {
            return null;
        }
        $request = $this->changeRequests->find($event->id, $pending->id);
        $read = $request instanceof EventChangeRequest ? $request : null;

        return [
            'words' => $words,
            'reason' => $read?->reason,
            'asked' => $read?->createdAt->setTimezone($this->organization->zone())->format('l j F'),
            'withdraw' => $this->urls->route('portal.teaching.changeRequests.withdraw', ['eventId' => $event->id, 'eventChangeRequestId' => $pending->id]),
        ];
    }

    /**
     * The roster at one meeting.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    private function card(string $eventId, string $meetingId): string
    {
        return $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
    }
}
