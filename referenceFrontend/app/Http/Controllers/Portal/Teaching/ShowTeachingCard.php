<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementRequest;
use App\ApiClient\ReimbursementRequestList;
use App\ApiClient\ReimbursementRequestState;
use App\ApiClient\Relationship;
use App\Enums\ScanTone;
use App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement;
use App\Http\Controllers\Portal\Teaching\Practice\PracticeResets;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Events\ChangeRequestReader;
use App\Services\Events\CheckInTabletsCard;
use App\Services\Events\EarlyCheckIns;
use App\Services\Events\RosterActions;
use App\Services\Events\RosterReader;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Portal\TeachingTime;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Events\ChangeRequestWords;
use App\Support\Events\GuestWords;
use App\Support\Events\MeetingChoice;
use App\Support\Events\PracticeId;
use App\Support\Events\RosterLine;
use App\Support\Portal\RosterScreen;
use App\Support\Portal\RosterScreens;
use App\Support\Portal\TeachingCardTour;
use App\Support\Tours\Tour;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/{eventId}`, and `/meetings/{meetingId}` under it: a class's roster, on the
 * member's side, laid out in the order an instructor works (docs/design.md POR-12, EVT-9, EVT-10, EVT-11,
 * EVT-40, INS-2, AGR-6), for a phone first. The class as the server answers it (`readEvent`), drawn by
 * the screen of its roster type (`rosterType`, EVT-1, {@see RosterScreens}), and by the standard roster's
 * for a type that has none or an event that answers none: the screen says what each row gives beyond the
 * card's own, how Submit's box counts, and whether the card's guided tour is offered. Everything below is
 * the same on every screen.
 *
 * The top, always: the title, one line of when the meeting chosen is and where ({@see self::whenWhere()}),
 * for a class of several meetings the meetings as a choice by date, the one on today chosen, or else the
 * next, or else the last ({@see MeetingChoice}), and the summary ({@see self::summary()}): how many of
 * the roster are here, the guests, how many wait to sign and how many completed, and, from the
 * person's own time at the meeting for a timed class, when it started ({@see TeachingTime}); once
 * attendance is submitted, "Attendance submitted" with the counts in its place. Under it: Start class
 * for a timed class until it is pressed, End class at a meeting before the last once started, Scan a code (the scan panel, drawn hidden for public/assets/portal/scan.js
 * to show where the browser can open a camera, with the answer kept for this page,
 * {@see RosterActions::scanned()}), and Add a walk-in with its code panel and the line of people paying
 * ({@see TeachingWalkIns}); none of them once attendance is submitted. Under the walk-in, the code panel of
 * the code to sign this browser made last ({@see TeachingSignatureRequests}), while the class is
 * not canceled and its attendance not submitted.
 *
 * Then the roster ({@see RosterReader}) in groups, each a heading with its count, so the next person is
 * near the top ({@see self::groups()}): Waiting to sign while anyone is, Not here yet, Here; once
 * attendance is submitted, Here and Did not come. Each person is a row of the kit with one button: Show
 * code to sign for a person waiting to sign, under the line of where their newest link went, drawn
 * disabled where the person may not take the attendance; Check in for a person not here yet, and for one
 * who arrived and has nothing left to sign, whom the second check-in checks in; for a person here, once the last meeting has started and the class grants
 * a certification, Mark completed, or the form that names which were earned where it grants more than one,
 * where the screen offers it ({@see RosterScreen::offersCompletion()}); and More, the person's sheet ({@see ShowRosterPerson}), with the rare acts. Every press is a form that
 * posts to a route of this page and comes back to the roster at the same meeting ({@see RosterActions}).
 * A refusal of one is shown beside it, in the server's words; a check-in or Start class answered as too
 * early opens the kit's confirm box with the server's words and one button that sends it again confirmed
 * ({@see EarlyCheckIns}). Submit attendance stands at the foot of the roster once the last meeting has
 * started, behind a box that counts what is about to be submitted; for a timed class it reads Submit
 * attendance and end class, since submitting ends it.
 *
 * Above the foot, the card of the check-in tablets ({@see CheckInTabletsCard}), from which a tablet is pointed
 * at the class and released.
 *
 * At the very foot, quiet: Ask to move and Ask to cancel, each opening its form ({@see ShowAskToMove},
 * {@see ShowAskToCancel}, EVT-11); where the event answers that a change by this person would be made at
 * once (`yours.mayMoveOrCancel`), Move and Cancel class. While a request of the class waits for an admin,
 * its notice stands there, with its reason and the day it was asked, read from the class's requests
 * ({@see ChangeRequestReader}), and Withdraw behind the kit's "are you sure" ({@see WithdrawChangeRequest});
 * the two buttons are then drawn only where they read Move and Cancel class. Neither asks first whether
 * the person may ask: the server refuses where they may not, in its own words at the top. Beside them,
 * while the class is not canceled, Message the class, opening its form ({@see ShowClassMessage}), drawn
 * disabled where the class's own answer says the person may not message its people now
 * (`yours.mayMessage`); Links, opening the form of the class's own links ({@see ShowClassLinks}), drawn
 * disabled where the class's own answer says the person may not set them now (`yours.maySetLinks`); and for
 * a class, Edit the course ({@see CourseTextEntry}), drawn disabled for a
 * person not on the course's list of instructors.
 *
 * Under the foot, the person's own reimbursement requests on the class (`listPersonReimbursementRequests`, PAY-74,
 * PAY-78), each with its amount, what it was for and where it stands, the treasurer's reason beside one declined
 * or voided, and Withdraw behind the kit's "are you sure" beside one that waits ({@see WithdrawReimbursement});
 * then Ask for a reimbursement, opening its form ({@see ShowAskReimbursement}), drawn disabled with the kit's
 * sentence for a person who may not ask, as their relationship to the class gives it. A class canceled or
 * submitted still offers it, since supplies bought are owed either way. Its presses redraw that part alone
 * ({@see self::REIMBURSEMENTS}).
 *
 * Whether the person may take the attendance is the class's own answer (`yours.mayTakeAttendance`),
 * since an instructor holds that permission for their own class alone and no read of what the person
 * holds can say so. Where it says they may not, each control that taking the attendance needs is drawn
 * disabled with the kit's sentence (docs/codingStandards.md, Pages), in place of being left out: each
 * row's one button and each act of its sheet, Scan a code, Add a walk-in while the class is not canceled
 * and its attendance not submitted, Submit attendance once it can be submitted, and Show code to sign.
 * Once the attendance is submitted, a person who may not take it is shown the marks in words with no
 * button: the class's instructors take nothing more once it is submitted (EVT-11).
 *
 * The walk-in costs the card one call, and the time one more, for a timed class's entries, and the
 * signature requests one more where someone waits to sign or a code to sign is kept; each read of
 * the card drops the secret of a code kept past the moment it runs out ({@see TeachingWalkIns::dropRunOut()},
 * {@see TeachingSignatureRequests::dropRunOut()}).
 * Every press acts in place (public/assets/parts.js): each names the parts of the card its answer
 * redraws, by the sets of this class ({@see self::ROSTER}, {@see self::SCAN}, {@see self::TIME},
 * {@see self::FOOT}, {@see self::WHOLE}), and its refusal is drawn beside it ({@see self::refusals()}).
 * The card shows the codes, the roster and the people paying as they were when it was loaded, and the
 * browser's reload shows them as they now are. While the person's second factor is not live the server
 * refuses the roster, and the refusal leads them to give it again, or to set one up, and back here.
 *
 * The practice class (docs/design.md EVT-48, POR-21) is drawn as any class, since the server answers it as one,
 * marked by its id ({@see PracticeId}). Above it stands a banner that says it is practice, with Take the tour
 * and Start over ({@see PracticeResets}), and its guided tour ({@see TeachingCardTour}), which starts by itself
 * the first time and at once after Take the tour; drawn with its attendance submitted, it carries the mark
 * public/assets/portal/practice.js keeps the practice class as done by. A real class's card offers the tour, on
 * the practice class whose id the classes on today give ({@see TeachingClasses::practiceId()}), where its roster
 * type offers it.
 */
final readonly class ShowTeachingCard
{
    /** The page's title where the class cannot be read. */
    public const string TITLE = 'Teaching';

    /**
     * The parts of the card a mark of the roster redraws (public/assets/parts.js): the place of a check-in
     * too early, the summary, the codes, the roster and Submit attendance with its count, which show the
     * same people. Each row's press and its sheet, Show code to sign and the code to sign's New code and
     * Close name it; the admin's attendance page draws the same parts, so the row and the sheet are one.
     */
    public const string ROSTER = 'cardEarly cardFacts cardCodes cardRoster cardSubmit';

    /** The parts a scan redraws: the roster's, with the scan panel and its answer; Add a walk-in, which a scan's answer offers, and its code's New code and Close name it too. */
    public const string SCAN = 'cardEarly cardFacts cardScan cardCodes cardRoster cardSubmit';

    /** The parts Start class and End class redraw: the place of a press too early, the summary with the person's own times, and the two buttons. */
    public const string TIME = 'cardEarly cardFacts cardTime';

    /** The part the class's requests redraw: the card's foot, with Ask to move, Ask to cancel and a request that waits. */
    public const string FOOT = 'cardFoot';

    /** The part the person's reimbursement requests on the class redraw: the asks, Withdraw and Ask for a reimbursement. */
    public const string REIMBURSEMENTS = 'cardReimbursements';

    /** The parts of the card a save of the class's links redraws: the head, where they are shown, and the foot. */
    public const string LINKS = 'cardHead cardFoot';

    /** The parts Submit attendance redraws: the whole card, the summary first, since a submitted card offers nothing more to press. */
    public const string WHOLE = 'cardFacts cardEarly cardTime cardScan cardCodes cardRoster cardSubmit cardFoot';

    /** What the practice class's banner says. */
    public const string PRACTICE_BANNER = 'Practice class. These people are made up, and nothing here is saved, charged or sent.';

    /** What the page is told, once, where Take the tour has just set the practice class for the tour, so it starts at once. */
    public const string TOUR_NOW = 'practiceTour';

    /** The id of the form Add a walk-in sends. */
    public const string WALK_IN_FORM = 'walkInNewCode';

    /** The most of the person's reimbursement requests on one class the card shows. */
    public const int REIMBURSEMENTS_SHOWN = 25;

    /** What the button that opens the form asking for a reimbursement reads. */
    public const string ASK_FOR_REIMBURSEMENT = 'Ask for a reimbursement';

    /** What the button that opens the form asking to move the class reads. */
    public const string ASK_TO_MOVE = 'Ask to move';

    /** What the button that opens the form asking to cancel the class reads. */
    public const string ASK_TO_CANCEL = 'Ask to cancel';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterReader  $roster  The roster at the meeting.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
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
     * @param  TeachingSignatureRequests  $signing  The signature requests of the people waiting to sign.
     * @param  RosterScreens  $screens  The screen of each roster type.
     * @param  CheckInTabletsCard  $tablets  The card of the check-in tablets.
     * @param  CourseTextEntry  $courseText  Edit the course, among the rare acts of a class.
     * @param  TeachingClasses  $classes  The practice class's id, which a real class's card offers the tour on.
     * @param  AdminFeedback  $feedback  Whether Take the tour has just set the practice class for the tour.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RosterReader $roster,
        private PortalResponses $responses,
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
        private TeachingSignatureRequests $signing,
        private RosterScreens $screens,
        private CheckInTabletsCard $tablets,
        private CourseTextEntry $courseText,
        private TeachingClasses $classes,
        private AdminFeedback $feedback,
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
        $this->access->token();
        $this->walkIns->dropRunOut();
        $this->signing->dropRunOut();
        $personId = $this->access->id();
        // The person's own asks on the class go in the card's first round, with the class, and so do the
        // classes on today, where a real class's card finds the practice class to offer the tour on.
        if (! PracticeId::is($eventId)) {
            $this->classes->askPractice();
        }
        $askedReimbursements = $personId === null ? null : $this->pool->listPersonReimbursementRequests($personId, eventId: $eventId, limit: self::REIMBURSEMENTS_SHOWN);
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', self::TITLE);
        }
        // The tablets and the course are read with the card's first reads once the class is given.
        $askedTablets = $this->tablets->ask($eventId);
        $askedCourse = $this->courseText->ask($event);
        $screen = $this->screens->for($event->rosterType);
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $meeting = MeetingChoice::chosen($event->meetings, $meetingId, $now, $zone);
        if ($meeting === null && $meetingId !== null) {
            throw new NotFoundHttpException('The class has no such meeting.');
        }
        $submittable = RosterActions::submittable($event, $now);
        $lines = $meeting === null ? [] : $this->roster->lines($eventId, $meeting->id);
        $permitted = $event->yours?->mayTakeAttendance === true;
        $time = $meeting === null ? ['timed' => false, 'line' => null] : $this->time->of($event, $meeting, $submittable);
        $walkIn = $permitted && is_array($lines) && $meeting !== null && $event->attendanceSubmittedAt === null ? $this->walkIns->of($request, $event, $meeting->id) : null;
        $faults = FormFaults::fromSession($this->session);
        $early = $meeting === null ? null : $this->early($request, $faults, $eventId, $meeting->id);
        $roster = is_array($lines) && $meeting !== null;
        $completes = $roster && $submittable && ($event->grantedCertifications ?? []) !== [] && $screen->offersCompletion();
        $signing = $roster && $event->attendanceSubmittedAt === null && $event->cancellation === null ? $this->signing->of(
            $request, $event, $lines,
            fn (string $registrationId, string $checkInId): string => $this->urls->route('portal.teaching.signatureRequests', ['eventId' => $eventId, 'meetingId' => $meeting->id, 'eventRegistrationId' => $registrationId, 'eventCheckInId' => $checkInId]),
            $this->urls->route('portal.teaching.signingCode.close', ['eventId' => $eventId, 'meetingId' => $meeting->id]),
            $permitted,
        ) : null;

        return new Response($this->views->make('portal.teaching.card', [
            'event' => $event,
            'whenWhere' => self::whenWhere($event, $meeting, $zone),
            'summary' => self::summary($event, $meeting, $roster ? $lines : null, $time['line']['words'] ?? null),
            'meetings' => $meeting === null ? [] : $this->meetingChoices($event, $meeting, $zone),
            'groups' => $roster ? self::groups($lines, $event->attendanceSubmittedAt !== null, fn (RosterLine $line): array => $this->row($request, $screen, $event, $meeting, $line, $completes, $signing['rows'][$line->checkInId ?? ''] ?? null)) : [],
            'rosterRefused' => is_array($lines) || $event->attendanceSubmittedAt !== null ? null : $lines,
            'editable' => $permitted || $event->attendanceSubmittedAt === null,
            'permitted' => $permitted,
            'submit' => $submittable && $roster ? $this->submit($request, $screen, $event, $meeting, $lines, $time['timed'], $walkIn['paying'] ?? 0) : null,
            'scan' => $roster && $event->attendanceSubmittedAt === null ? $this->scan($event, $meeting, $walkIn['make'] ?? null) : null,
            'walkIn' => $walkIn,
            'walkInWithheld' => ! $permitted && $roster && $event->attendanceSubmittedAt === null && $event->cancellation === null,
            'signing' => $signing,
            'time' => $time['line'],
            'faults' => $faults,
            'early' => $early,
            'refused' => self::refusals($faults, $early !== null),
            'back' => $this->urls->route('portal.classes'),
            'pending' => $this->pending($event),
            'ask' => $this->ask($event),
            'tour' => $screen->offersTour(),
            'practice' => $this->practice($eventId, $event),
            'tourPage' => $this->tourPage($eventId, $screen->offersTour()),
            'tablets' => $this->tablets->of($eventId, 'portal.teaching', $askedTablets),
            'message' => $this->message($event),
            'linksAct' => $this->links($event),
            'editCourse' => $this->courseText->of($event, $askedCourse),
            'reimbursements' => $this->reimbursements($request, $event, $askedReimbursements?->answer()),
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
     * Where the refusal of the last press is drawn: beside the control that was pressed, inside the part
     * its press redraws (docs/codingStandards.md, Pages), by the name of the form it refused. A row's own
     * press, Check in, Mark completed or Completed, and Show code to sign or the code to sign's New code,
     * in that person's row (`rows`, by the registration); Start class and End class over the two buttons
     * (`time`); a scan in the scan's place (`scan`); Add a walk-in and its code's New code and Close by the
     * walk-in's panel (`walkIn`); Submit attendance over its button (`submit`); Withdraw in the card's foot
     * (`foot`); Withdraw of a reimbursement request in its part (`reimbursements`). Any other form's refusal names no place of the card, and is drawn as a notice (`page`). A
     * check-in or Start class too early draws its confirm box in place of any. The admin's attendance page draws
     * its own by it too.
     *
     * @param  FormFaults  $faults  What the last form left.
     * @param  bool  $early  Whether the last press was answered as too early, which its confirm box shows.
     * @return array{rows: array<string, ShownRefusal>, time: ?ShownRefusal, scan: ?ShownRefusal, walkIn: ?ShownRefusal, submit: ?ShownRefusal, foot: ?ShownRefusal, reimbursements: ?ShownRefusal, page: ?ShownRefusal}
     */
    public static function refusals(FormFaults $faults, bool $early): array
    {
        $placed = ['rows' => [], 'time' => null, 'scan' => null, 'walkIn' => null, 'submit' => null, 'foot' => null, 'reimbursements' => null, 'page' => null];
        $form = $faults->form;
        $refusal = $faults->refusal;
        if ($early || $form === null || $refusal === null) {
            return $placed;
        }
        foreach (['checkIn', 'completion', 'signingCode'] as $control) {
            $prefix = RosterActions::form($control, '');
            if (str_starts_with($form, $prefix) && strlen($form) > strlen($prefix)) {
                // A code's press names its document after a space ({@see TeachingSignatureRequests::codeForm()}): its refusal is the row's.
                $placed['rows'][explode(' ', substr($form, strlen($prefix)))[0]] = $refusal;

                return $placed;
            }
        }
        if (str_starts_with($form, WithdrawReimbursement::FORM)) {
            $placed['reimbursements'] = $refusal;

            return $placed;
        }
        $place = match ($form) {
            TeachingTime::START_FORM, TeachingTime::END_FORM => 'time',
            RosterActions::SCANNED => 'scan',
            TeachingWalkIns::FORM => 'walkIn',
            RosterActions::SUBMIT_FORM => 'submit',
            WithdrawChangeRequest::FORM => 'foot',
            default => 'page',
        };
        $placed[$place] = $refusal;

        return $placed;
    }

    /**
     * The one line under the title: the day of the meeting chosen, its times, and where the class is,
     * each where the server says.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  ?CalendarMeeting  $meeting  The meeting chosen; null where there is none.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function whenWhere(CalendarEvent $event, ?CalendarMeeting $meeting, \DateTimeZone $zone): string
    {
        $said = [];
        if ($meeting !== null) {
            $starts = $meeting->startsAt->setTimezone($zone);
            $said[] = $starts->format('D j F');
            $said[] = $starts->format('g:i a').' to '.$meeting->endsAt->setTimezone($zone)->format('g:i a');
        }
        $where = TeachingClasses::where($event);
        if ($where !== null && $where !== '') {
            $said[] = $where;
        }

        return implode(' · ', $said);
    }

    /**
     * The summary at the top: how many of the roster are here of how many are on it, the guests (those
     * here once anyone is, and otherwise those coming), how many wait to sign, how many completed,
     * and the person's own times at the meeting where the class is timed. Where the roster could not be
     * read, the counts are the server's own for the class and the meeting. Once attendance is submitted,
     * `submitted` holds the words that count what was submitted, empty where the roster could not be read,
     * as it cannot once an instructor's reach over the class has ended.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  ?CalendarMeeting  $meeting  The meeting chosen; null where there is none.
     * @param  ?list<RosterLine>  $lines  The roster at the meeting; null where it could not be read.
     * @param  ?string  $times  What the person's own time entry says; null for none.
     * @return array{here: ?int, of: ?int, guests: ?string, waiting: int, completed: int, times: ?string, submitted: ?string}
     */
    public static function summary(CalendarEvent $event, ?CalendarMeeting $meeting, ?array $lines, ?string $times): array
    {
        $here = $lines === null ? null : array_values(array_filter($lines, static fn (RosterLine $line): bool => $line->checkedInAt !== null));
        $coming = $lines === null ? $event->registeredGuestCount : array_sum(array_map(static fn (RosterLine $line): int => $line->guests, $lines));
        $guestsHere = $here === null ? $meeting?->guestsCheckedInCount : array_sum(array_map(static fn (RosterLine $line): int => $line->guestsPresent ?? 0, $here));
        $anyHere = $here === null ? ($meeting->checkedInCount ?? 0) > 0 : $here !== [];
        $guests = match (true) {
            $coming === null || $coming < 1 => null,
            $anyHere => GuestWords::guests($guestsHere ?? 0).' here',
            default => GuestWords::guests($coming),
        };

        return [
            'here' => $here === null ? $meeting?->checkedInCount : count($here),
            'of' => $lines === null ? $event->registeredCount : count($lines),
            'guests' => $guests,
            'waiting' => $lines === null ? 0 : count(array_filter($lines, static fn (RosterLine $line): bool => $line->waiting())),
            'completed' => $lines === null ? 0 : count(array_filter($lines, static fn (RosterLine $line): bool => $line->completed)),
            'times' => $times,
            'submitted' => $event->attendanceSubmittedAt === null ? null : ($lines === null ? '' : RosterActions::counts($lines)),
        ];
    }

    /**
     * The roster in groups, each with its heading and the rows the page gives for its people, by name, and
     * each drawn only where it has anyone: Waiting to sign ({@see RosterLine::waiting()}), Not here yet,
     * a person who arrived with nothing left to sign among them, and Here; once attendance is submitted,
     * Here and Did not come.
     *
     * @param  list<RosterLine>  $lines  The roster at the meeting.
     * @param  bool  $submitted  Whether attendance is submitted.
     * @param  \Closure(RosterLine): array<string, mixed>  $row  What one row is given.
     * @return list<array{heading: string, testid: string, rows: list<array<string, mixed>>}>
     */
    public static function groups(array $lines, bool $submitted, \Closure $row): array
    {
        $here = static fn (RosterLine $line): bool => $line->checkedInAt !== null;
        $waiting = static fn (RosterLine $line): bool => $line->waiting();
        $sorted = $submitted
            ? [['Here', 'here', $here], ['Did not come', 'didNotCome', static fn (RosterLine $line): bool => ! $here($line)]]
            : [['Waiting to sign', 'waiting', $waiting], ['Not here yet', 'notHereYet', static fn (RosterLine $line): bool => ! $here($line) && ! $waiting($line)], ['Here', 'here', $here]];
        $groups = [];
        foreach ($sorted as [$heading, $testid, $belongs]) {
            $people = array_values(array_filter($lines, $belongs));
            if ($people !== []) {
                $groups[] = ['heading' => $heading, 'testid' => $testid, 'rows' => array_map($row, $people)];
            }
        }

        return $groups;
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
     * What one row of the kit's roster is given: the person's marks, Check in with its key, More, and,
     * where the row offers it ($completes), Mark completed: where the course grants more than one
     * certification, it opens the form that names which were earned, and a row marked completed names
     * those earned where they are fewer than it grants. Then what the screen gives the row beyond them
     * ({@see RosterScreen::row()}).
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  RosterScreen  $screen  The screen of the class's roster type.
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting chosen.
     * @param  RosterLine  $line  The person.
     * @param  bool  $completes  Whether Mark completed is the button of a row here: the last meeting has started and the class grants a certification.
     * @param  ?array{action: string, key: string, permitted: bool, sent: ?string}  $signing  Show code to sign and the line of the newest link, for a person waiting to sign; null for none.
     * @return array<string, mixed>
     */
    private function row(Request $request, RosterScreen $screen, CalendarEvent $event, CalendarMeeting $meeting, RosterLine $line, bool $completes, ?array $signing): array
    {
        $at = ['eventId' => $event->id, 'meetingId' => $meeting->id, 'eventRegistrationId' => $line->registrationId];
        $granted = $event->grantedCertifications ?? [];

        return [
            'line' => $line,
            'photo' => $line->photo,
            'checkIn' => $line->checkedInAt === null && ! $line->waiting() ? $this->urls->route('portal.teaching.checkIn', $at) : null,
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'completion' => $completes ? $this->urls->route('portal.teaching.completion', $at) : null,
            'completionForm' => $completes && count($granted) > 1 && ! $line->completed ? $this->urls->route('portal.teaching.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'more' => $this->urls->route('portal.teaching.person', $at),
            'signing' => $signing,
            'sent' => $signing['sent'] ?? null,
            ...$screen->row($event, $meeting, $line),
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, in the screen's words, and the line that says where a walk-in is still paying.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  RosterScreen  $screen  The screen of the class's roster type.
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting chosen, which a refusal comes back to.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, so submitting also ends it.
     * @param  int  $paying  How many people are paying with an event walk-in code.
     * @return array{action: string, key: string, etag: string, label: string, words: string, paying: ?string, permitted: bool} Submit, with the class's version tag as this card read it, and whether the class says the person may submit its attendance (`maySubmitAttendance`), which is not always whether they may take it.
     */
    private function submit(Request $request, RosterScreen $screen, CalendarEvent $event, CalendarMeeting $meeting, array $lines, bool $timed, int $paying): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('portal.teaching.submit', ['eventId' => $event->id, 'meetingId' => $meeting->id]),
            'key' => $this->keys->forForm($request, RosterActions::SUBMIT_FORM),
            'etag' => RecordTags::forForm($request, RosterActions::SUBMIT_FORM, $event->etag),
            'words' => $screen->counts($lines),
            'paying' => RosterActions::stillPaying($paying),
            'permitted' => $event->yours?->maySubmitAttendance === true,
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
     * @return ?array{move: string, cancel: string, moveWords: string, cancelWords: string, atOnce: bool} Null where neither is drawn; `atOnce` where the change is made at once, so its form, saved, leads to the page drawn whole.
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
            'atOnce' => $atOnce,
        ];
    }

    /**
     * Message the class: where its form is, and whether the person may send it now, as the class's own
     * answer says (`yours.mayMessage`).
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?array{address: string, allowed: bool} Null for a canceled class, which has no such act.
     */
    private function message(CalendarEvent $event): ?array
    {
        if ($event->cancellation !== null) {
            return null;
        }

        return [
            'address' => $this->urls->route('portal.teaching.message', ['eventId' => $event->id]),
            'allowed' => $event->yours?->mayMessage === true,
        ];
    }

    /**
     * Links: where the form of the class's own links is, and whether the person may set them now, as the
     * class's own answer says (`yours.maySetLinks`).
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?array{address: string, allowed: bool} Null for a canceled class, whose links are not set.
     */
    private function links(CalendarEvent $event): ?array
    {
        if ($event->cancellation !== null) {
            return null;
        }

        return [
            'address' => $this->urls->route('portal.teaching.links', ['eventId' => $event->id]),
            'allowed' => $event->yours?->maySetLinks === true,
        ];
    }

    /**
     * The request of the class that waits for an admin, as its notice draws it: what was asked, the reason
     * and the day, where the class's requests can be read, and Withdraw.
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?array{words: string, reason: ?string, asked: ?string, withdraw: string, etag: ?string} Null where none waits; the reason, the day and the request's version tag are null where the requests cannot be read.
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
            'etag' => $read?->etag,
        ];
    }

    /**
     * The person's own reimbursement requests on the class, as the card's part draws them, with where Ask for a
     * reimbursement opens its form.
     *
     * @param  Request  $request  The request, for the version tag a form drew.
     * @param  CalendarEvent  $event  The class.
     * @param  ReimbursementRequestList|Refusal|null  $listed  The person's requests on it; null where who is calling is not known.
     * @return array{requests: list<array{request: ReimbursementRequest, withdraw: ?string, etag: ?string}>, refused: ?ShownRefusal, ask: string, relationships: list<Relationship>}
     */
    private function reimbursements(Request $request, CalendarEvent $event, ReimbursementRequestList|Refusal|null $listed): array
    {
        // The person asks for their own; a class is named on an ask only by a person the class names (PAY-74).
        $personId = $this->access->id();
        $named = $personId !== null && array_filter($event->instructors ?? [], static fn (object $instructor): bool => $instructor->id === $personId) !== [];
        $requests = [];
        foreach ($listed instanceof ReimbursementRequestList ? $listed->items : [] as $asked) {
            $waits = $asked->state === ReimbursementRequestState::Waiting;
            $requests[] = [
                'request' => $asked,
                'withdraw' => $waits ? $this->urls->route('portal.teaching.reimbursements.withdraw', ['eventId' => $event->id, 'reimbursementRequestId' => $asked->id]) : null,
                'etag' => $waits ? RecordTags::forForm($request, WithdrawReimbursement::form($asked->id), $asked->etag) : null,
            ];
        }

        return [
            'requests' => $requests,
            'refused' => $listed instanceof Refusal ? ShownRefusal::of($listed) : null,
            'ask' => $this->urls->route('portal.teaching.reimbursements.new', ['eventId' => $event->id]),
            'relationships' => $named ? [Relationship::Own] : [],
        ];
    }

    /**
     * What the practice class's card draws above the class: the banner, Start over, its guided tour, where Take
     * the tour opens, whether the tour starts at once, and whether its attendance is submitted, which the card
     * marks for the browser to keep the practice class as done; null for any other class.
     *
     * @param  string  $eventId  The class.
     * @param  CalendarEvent  $event  The class as the server answers it.
     * @return ?array{banner: string, startOver: string, tour: Tour, tourAddress: string, tourNow: bool, done: bool}
     */
    private function practice(string $eventId, CalendarEvent $event): ?array
    {
        if (! PracticeId::is($eventId)) {
            return null;
        }

        return [
            'banner' => self::PRACTICE_BANNER,
            'startOver' => $this->urls->route('portal.teaching.practice.startOver', ['eventId' => $eventId]),
            'tour' => TeachingCardTour::tour(),
            'tourAddress' => $this->urls->route('portal.teaching.practice.tour', ['eventId' => $eventId]),
            'tourNow' => ($this->feedback->kept(self::TOUR_NOW)['now'] ?? null) === '1',
            'done' => $event->attendanceSubmittedAt !== null,
        ];
    }

    /**
     * Where a real class's card offers its guided tour: Take the tour on the practice class; null on the
     * practice class itself, on a roster type that offers no tour, and where no practice class is listed.
     *
     * @param  string  $eventId  The class.
     * @param  bool  $offered  Whether the class's roster type offers the tour.
     */
    private function tourPage(string $eventId, bool $offered): ?string
    {
        $practiceId = $offered && ! PracticeId::is($eventId) ? $this->classes->practiceId() : null;

        return $practiceId === null ? null : $this->urls->route('portal.teaching.practice.tour', ['eventId' => $practiceId]);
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
