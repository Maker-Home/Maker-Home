<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementRequest;
use App\ApiClient\ReimbursementRequestList;
use App\ApiClient\ReimbursementRequestState;
use App\ApiClient\Session;
use App\Enums\ScanTone;
use App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement;
use App\Http\Controllers\Portal\Teaching\Practice\PracticeResets;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingSessions;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Portal\TeachingTime;
use App\Services\Portal\TeachingWalkIns;
use App\Services\Sessions\EarlyCheckIns;
use App\Services\Sessions\RosterActions;
use App\Services\Sessions\RosterReader;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\RosterScreen;
use App\Support\Portal\RosterScreens;
use App\Support\Portal\TeachingCardTour;
use App\Support\Portal\TeachingStage;
use App\Support\Sessions\GuestWords;
use App\Support\Sessions\PracticeId;
use App\Support\Sessions\RosterLine;
use App\Support\Tours\Tour;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/teaching/{sessionId}`: a class's roster, on the member's side, laid out in the order an instructor
 * works and read by where the class stands ({@see TeachingStage}: before check-in opens, at the door, in
 * progress, ended, submitted) (docs/design.md POR-12, EVT-9, EVT-10, EVT-11, EVT-40, EVT-46, INS-2, AGR-6), for a
 * phone first. The class as the server answers it (`readSession`), drawn by the screen of its roster type
 * (`rosterType`, EVT-1, {@see RosterScreens}), and by the standard roster's for a type that has none or a session
 * that answers none: the screen says what each row gives beyond the card's own, how Submit's box counts, and
 * whether the card's guided tour is offered. Everything below is the same on every screen.
 *
 * The head: the title, one line of when the class is and where ({@see self::whenWhere()}), the chip of its stage,
 * and Class options, which opens the class's sheet ({@see ShowClassOptions}). The summary ({@see self::summary()}):
 * how many of the roster are here, or how many are registered before check-in opens, the guests, how many wait
 * to sign and how many completed, from the person's own time at the class for a timed class when it started
 * ({@see TeachingTime}), the pricing levels' counts, and where the server gives counts of messages, how many there
 * are and how many are unread to the person, which opens the class's threads ({@see ShowClassMessages}); once
 * attendance is submitted, "Attendance submitted" with the counts in its place.
 *
 * The bar (<x-action-bar>), under the thumb on a phone: Scan, which opens the camera of the scan panel (drawn
 * hidden for public/assets/portal/scan.js to show where the browser can open a camera, with the answer kept for
 * this page, {@see RosterActions::scanned()}); the stage's primary act ({@see self::primary()}): Start class for a
 * timed class until it is pressed, End class once started while attendance cannot be submitted, otherwise Submit
 * attendance once the class has started, behind a box that counts what is about to be submitted, which for a
 * timed class reads Submit attendance and end class, since submitting ends it; and Walk-in, which makes a
 * session walk-in code ({@see TeachingWalkIns}), whose code panel and the line of people paying stand under the
 * summary. None of them once attendance is submitted. Under the walk-in, the code panel of the code to sign this
 * browser made last ({@see TeachingSignatureRequests}), while the class is not canceled and its attendance not
 * submitted.
 *
 * Then the roster ({@see RosterReader}) in groups, each a heading with its count, in the stage's order, the group
 * the instructor works next first ({@see self::groups()}). Each person is a row of the kit: the badge of their
 * messages, filled while any is unread to the person, which opens their thread ({@see ShowTeachingMessages}); one
 * button by the stage: none before check-in opens; Show code for a person waiting to sign, under the line of
 * where their newest link went, drawn disabled where the person may not take the attendance; Check in for a
 * person not here yet, and for one who arrived and has nothing left to sign, whom the second check-in checks in,
 * drawn secondary once the class has ended; for a person here, once the class has started and the class grants a
 * certification, Mark completed, primary once it has ended, or the form that names which were earned where it
 * grants more than one, where the screen offers it ({@see RosterScreen::offersCompletion()}); and More, the
 * person's sheet ({@see ShowRosterPerson}), with every act in sections. Every press is a form that posts to a route
 * of this page and comes back to the roster ({@see RosterActions}). A refusal of one is shown beside it, in the
 * server's words; a check-in or Start class answered as too early opens the kit's confirm box with the server's
 * words and one button that sends it again confirmed ({@see EarlyCheckIns}).
 *
 * Under the roster, the person's own reimbursement requests on the class (`listPersonReimbursementRequests`,
 * PAY-74, PAY-78), each with its amount, what it was for and where it stands, the treasurer's reason beside one
 * declined or voided, and Withdraw behind the kit's "are you sure" beside one that waits
 * ({@see WithdrawReimbursement}). Its presses redraw that part alone ({@see self::REIMBURSEMENTS}).
 *
 * Whether the person may take the attendance is the class's own answer (`yours.mayTakeAttendance`), since an
 * instructor holds that permission for their own class alone and no read of what the person holds can say so.
 * Where it says they may not, each control that taking the attendance needs is drawn disabled with the kit's
 * sentence (docs/codingStandards.md, Pages), in place of being left out: each row's one button and each act of
 * its sheet, Scan, Walk-in while the class is not canceled and its attendance not submitted, Submit attendance
 * once it can be submitted, and Show code. Once the attendance is submitted, a person who may not take it is
 * shown the marks in words with no button: the class's instructors take nothing more once it is submitted
 * (EVT-11).
 *
 * The walk-in costs the card one call, and the time one more, for a timed class's entries, and the signature
 * requests one more where someone waits to sign or a code to sign is kept; each read of the card drops the secret
 * of a code kept past the moment it runs out ({@see TeachingWalkIns::dropRunOut()},
 * {@see TeachingSignatureRequests::dropRunOut()}). Every press acts in place (public/assets/parts.js): each names
 * the parts of the card its answer redraws, by the sets of this class ({@see self::ROSTER}, {@see self::SCAN},
 * {@see self::TIME}, {@see self::FOOT}, {@see self::WHOLE}), and its refusal is drawn beside it
 * ({@see self::refusals()}). The card shows the codes, the roster and the people paying as they were when it was
 * loaded, and the browser's reload shows them as they now are. While the person's second factor is not live the
 * server refuses the roster, and the refusal leads them to give it again, or to set one up, and back here.
 *
 * The practice class (docs/design.md EVT-48, POR-21) is drawn as any class, since the server answers it as one,
 * marked by its id ({@see PracticeId}). Above it stands a banner that says it is practice, with Take the tour and
 * Start over ({@see PracticeResets}), and its guided tour ({@see TeachingCardTour}), which starts by itself the
 * first time and at once after Take the tour; drawn with its attendance submitted, it carries the mark
 * public/assets/portal/practice.js keeps the practice class as done by. A real class's card offers the tour, on
 * the practice class whose id the classes on today give ({@see TeachingSessions::practiceId()}), where its roster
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
    public const string ROSTER = 'cardEarly cardFacts cardCodes cardRoster cardBar';

    /** The parts a scan redraws: the roster's, with the scan panel and its answer; Add a walk-in, which a scan's answer offers, and its code's New code and Close name it too. */
    public const string SCAN = 'cardEarly cardFacts cardScan cardCodes cardRoster cardBar';

    /** The parts Start class and End class redraw: the place of a press too early, the head with the stage, the summary with the person's own times, the bar and the roster, whose order follows the stage. */
    public const string TIME = 'cardEarly cardHead cardFacts cardBar cardRoster';

    /**
     * The parts of the card a press from the class's options redraws ({@see ShowClassOptions}): the head, where the
     * note and the links are shown and the stage stands, and every part under it, since a move or a cancel made
     * at once changes all of them, and the reimbursement requests. Class options names them, and so does each of
     * its acts.
     */
    public const string FOOT = 'cardHead cardFacts cardEarly cardBar cardScan cardCodes cardRoster cardReimbursements';

    /** The part the person's reimbursement requests on the class redraw: the asks and Withdraw. */
    public const string REIMBURSEMENTS = 'cardReimbursements';

    /** The parts of the card a save of the class's links or its note redraws: those of a press from the class's options. */
    public const string LINKS = self::FOOT;

    /** The parts Submit attendance redraws: the whole card, the summary first, since a submitted card offers nothing more to press. */
    public const string WHOLE = 'cardFacts cardEarly cardHead cardBar cardScan cardCodes cardRoster';

    /** The parts a press of the bar's Start class or End class redraws: the stage changes the head, the bar and the roster's order. */
    public const string BAR = 'cardEarly cardHead cardFacts cardBar cardRoster';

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

    /** What the button in the card's head that opens the class's options reads, to a screen reader, and the title of the sheet. */
    public const string CLASS_OPTIONS = 'Class options';

    /** The title of the class's threads. */
    public const string MESSAGES = 'Messages';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterReader  $roster  The roster.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key each form that makes something carries.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Store  $sessionStore  What the last form left, kept again for the next page on the script's read.
     * @param  Factory  $views  Blade.
     * @param  RosterActions  $actions  The answer to the last scan.
     * @param  TeachingTime  $time  The person's own time at the class.
     * @param  TeachingWalkIns  $walkIns  The session walk-in.
     * @param  TeachingSignatureRequests  $signing  The signature requests of the people waiting to sign.
     * @param  RosterScreens  $screens  The screen of each roster type.
     * @param  ProgramTextEntry  $programText  Edit the program, among the rare acts of a class.
     * @param  TeachingSessions  $classes  The practice class's id, which a real class's card offers the tour on.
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
        private Store $sessionStore,
        private Factory $views,
        private RosterActions $actions,
        private TeachingTime $time,
        private TeachingWalkIns $walkIns,
        private TeachingSignatureRequests $signing,
        private RosterScreens $screens,
        private ProgramTextEntry $programText,
        private TeachingSessions $classes,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): Response
    {
        $this->access->token();
        $this->walkIns->dropRunOut();
        $this->signing->dropRunOut();
        $personId = $this->access->id();
        // The person's own asks on the class go in the card's first round, with the class, and so do the
        // classes on today, where a real class's card finds the practice class to offer the tour on.
        if (! PracticeId::is($sessionId)) {
            $this->classes->askPractice();
        }
        $askedReimbursements = $personId === null ? null : $this->pool->listPersonReimbursementRequests($personId, sessionId: $sessionId, limit: self::REIMBURSEMENTS_SHOWN);
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        // The program is read with the card's first reads, for the editor's assets that Edit the class's form needs.
        $askedProgram = $this->programText->ask($session);
        $screen = $this->screens->for($session->rosterType);
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $submittable = RosterActions::submittable($session, $now);
        $linesAsked = $this->roster->ask($sessionId);
        $timeAsked = $this->time->ask($sessionId);
        $lines = $this->roster->lines($sessionId, $linesAsked);
        $permitted = $session->yours?->mayTakeAttendance === true;
        $time = $this->time->of($session, $submittable, $timeAsked);
        $line = $time['line'];
        $arrived = is_array($lines) && array_filter($lines, static fn (RosterLine $one): bool => $one->checkedInAt !== null || $one->arrived) !== [];
        $stage = TeachingStage::of($session, $line !== null, $line['startedAt'] ?? null, $line['endedAt'] ?? null, $now, $arrived);
        $walkIn = $permitted && is_array($lines) && $session->attendanceSubmittedAt === null ? $this->walkIns->of($request, $session) : null;
        $faults = FormFaults::fromSession($this->sessionStore);
        $early = $this->early($request, $faults, $sessionId);
        $roster = is_array($lines);
        $completes = $roster && $submittable && ($session->grantedCertifications ?? []) !== [] && $screen->offersCompletion();
        $signing = $roster && $session->attendanceSubmittedAt === null && $session->cancellation === null ? $this->signing->of(
            $request, $session, $lines,
            fn (string $registrationId, string $checkInId): string => $this->urls->route('portal.teaching.signatureRequests', ['sessionId' => $sessionId, 'registrationId' => $registrationId, 'checkInId' => $checkInId]),
            $this->urls->route('portal.teaching.signingCode.close', ['sessionId' => $sessionId]),
            $permitted,
        ) : null;
        $submit = $submittable && $roster ? $this->submit($request, $screen, $session, $lines, $time['timed'], $walkIn['paying'] ?? 0) : null;
        $scan = $roster && $session->attendanceSubmittedAt === null ? $this->scan($session, $walkIn['make'] ?? null) : null;

        return new Response($this->views->make('portal.teaching.card', [
            'session' => $session,
            'whenWhere' => self::whenWhere($session, $zone),
            'stage' => $stage,
            'stageWords' => $stage->words($session, $line['startedAt'] ?? null, $line['endedAt'] ?? null, $now, $zone),
            'summary' => self::summary($session, $roster ? $lines : null, $line['words'] ?? null),
            'messages' => $roster ? $this->messages($session, $lines) : null,
            'groups' => $roster ? self::groups($lines, $stage, fn (RosterLine $one): array => $this->row($request, $screen, $session, $one, $completes, $signing['rows'][$one->checkInId ?? ''] ?? null, $stage)) : [],
            'rosterRefused' => is_array($lines) || $session->attendanceSubmittedAt !== null ? null : $lines,
            'editable' => $permitted || $session->attendanceSubmittedAt === null,
            'permitted' => $permitted,
            'submit' => $submit,
            'primary' => self::primary($stage, $line, $submit),
            'scan' => $scan,
            'walkIn' => $walkIn,
            'walkInWithheld' => ! $permitted && $roster && $session->attendanceSubmittedAt === null && $session->cancellation === null,
            'signing' => $signing,
            'time' => $line,
            'faults' => $faults,
            'early' => $early,
            'refused' => self::refusals($faults, $early !== null),
            'back' => $this->urls->route('portal.teaching'),
            'options' => $this->urls->route('portal.teaching.options', ['sessionId' => $sessionId]),
            'tour' => $screen->offersTour(),
            'practice' => $this->practice($sessionId, $session),
            'tourPage' => $this->tourPage($sessionId, $screen->offersTour()),
            'reimbursements' => $this->reimbursements($request, $session, $askedReimbursements?->answer()),
            'loads' => [
                'links' => $session->cancellation === null && $session->yours?->maySetLinks === true,
                'editor' => ($this->programText->of($session, $askedProgram)['allowed'] ?? false) === true,
            ],
        ])->render());
    }

    /**
     * The summary's line of messages, which opens the class's threads: how many messages the roster's threads
     * hold and how many are unread to the person; null where the server gives no counts, or none is written.
     *
     * @param  Session  $session  The class.
     * @param  list<RosterLine>  $lines  The roster.
     * @return ?array{words: string, unread: bool, href: string}
     */
    private function messages(Session $session, array $lines): ?array
    {
        $counted = array_values(array_filter($lines, static fn (RosterLine $line): bool => $line->messageCount !== null));
        $count = array_sum(array_map(static fn (RosterLine $line): int => $line->messageCount ?? 0, $counted));
        if ($counted === [] || $count < 1) {
            return null;
        }
        $unread = array_sum(array_map(static fn (RosterLine $line): int => $line->unreadMessageCount ?? 0, $counted));

        return [
            'words' => ($count === 1 ? '1 message' : $count.' messages').($unread > 0 ? ', '.$unread.' unread' : ''),
            'unread' => $unread > 0,
            'href' => $this->urls->route('portal.teaching.threads', ['sessionId' => $session->id]),
        ];
    }

    /**
     * The bar's primary act by the class's stage: Start class before the class starts where the person's time
     * gives it, End class while it runs where it gives that, and otherwise Submit attendance where attendance can
     * be submitted; null for none, as once it is submitted.
     *
     * @param  TeachingStage  $stage  Where the class stands.
     * @param  ?array{start: ?string, end: ?string}  $time  The person's own time at the class; null for none.
     * @param  ?array<string, mixed>  $submit  Submit attendance; null where it cannot be submitted.
     * @return ?string `start`, `end` or `submit`.
     */
    public static function primary(TeachingStage $stage, ?array $time, ?array $submit): ?string
    {
        return match (true) {
            $stage === TeachingStage::Submitted => null,
            in_array($stage, [TeachingStage::Before, TeachingStage::AtTheDoor], true) && ($time['start'] ?? null) !== null => 'start',
            $stage === TeachingStage::InProgress && ($time['end'] ?? null) !== null => 'end',
            $submit !== null => 'submit',
            default => null,
        };
    }

    /**
     * The confirm box of a press answered as too early: a check-in of a row sent again with a new key, or
     * Start class; null for none. A scan too early is answered in the scan panel's own line.
     *
     * @param  Request  $request  The request, for a check-in's key.
     * @param  FormFaults  $faults  What the last form left.
     * @param  string  $sessionId  The class.
     * @return ?array{words: string, action: string, method: string, confirm: string, key: ?string}
     */
    private function early(Request $request, FormFaults $faults, string $sessionId): ?array
    {
        $at = ['sessionId' => $sessionId];

        return EarlyCheckIns::box($faults, fn (string $form): ?array => match (true) {
            str_starts_with($form, RosterActions::form('checkIn', '')) => [
                'action' => $this->urls->route('portal.teaching.checkIn', [...$at, 'registrationId' => substr($form, strlen(RosterActions::form('checkIn', '')))]),
                'method' => 'post', 'confirm' => 'Check in', 'key' => $this->keys->forForm($request, $form),
            ],
            $form === TeachingTime::START_FORM => ['action' => $this->urls->route('portal.teaching.start', $at), 'method' => 'put', 'confirm' => 'Start class', 'key' => null],
            default => null,
        });
    }

    /**
     * Where the refusal of the last press is drawn: beside the control that was pressed, inside the part
     * its press redraws (docs/codingStandards.md, Pages), by the name of the form it refused. A row's own
     * press, Check in, Mark completed or Completed, and Show code or the code to sign's New code,
     * in that person's row (`rows`, by the registration); Start class and End class over the summary, above the
     * bar that holds them (`time`); a scan in the scan's place (`scan`); Walk-in and its code's New code and Close
     * by the walk-in's panel (`walkIn`); Submit attendance over the summary (`submit`); Withdraw of a request,
     * pressed in the class's options, as a notice at the top of the card (`foot`); Withdraw of a reimbursement
     * request in its part (`reimbursements`). Any other form's refusal names no place of the card, and is drawn as a notice (`page`). A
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
     * The one line under the title: the class's day, its times, and where it is, where the server says.
     *
     * @param  Session  $session  The class.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function whenWhere(Session $session, \DateTimeZone $zone): string
    {
        $starts = $session->startsAt->setTimezone($zone);
        $said = [$starts->format('D j F'), $starts->format('g:i a').' to '.$session->endsAt->setTimezone($zone)->format('g:i a')];
        $where = TeachingSessions::where($session);
        if ($where !== null && $where !== '') {
            $said[] = $where;
        }

        return implode(' · ', $said);
    }

    /**
     * The summary at the top: how many of the roster are here of how many are on it, the guests (those
     * here once anyone is, and otherwise those coming), how many wait to sign, how many completed,
     * and the person's own times at the class where it is timed. Where the roster could not be read, the
     * counts are the server's own for the class. Once attendance is submitted,
     * `submitted` holds the words that count what was submitted, empty where the roster could not be read,
     * as it cannot once an instructor's reach over the class has ended.
     *
     * @param  Session  $session  The class.
     * @param  ?list<RosterLine>  $lines  The roster; null where it could not be read.
     * @param  ?string  $times  What the person's own time entry says; null for none.
     * @return array{here: ?int, of: ?int, guests: ?string, waiting: int, completed: int, times: ?string, submitted: ?string}
     */
    public static function summary(Session $session, ?array $lines, ?string $times): array
    {
        $here = $lines === null ? null : array_values(array_filter($lines, static fn (RosterLine $line): bool => $line->checkedInAt !== null));
        $coming = $lines === null ? $session->registeredGuestCount : array_sum(array_map(static fn (RosterLine $line): int => $line->guests, $lines));
        $guestsHere = $here === null ? $session->guestsCheckedInCount : array_sum(array_map(static fn (RosterLine $line): int => $line->guestsPresent ?? 0, $here));
        $anyHere = $here === null ? ($session->checkedInCount ?? 0) > 0 : $here !== [];
        $guests = match (true) {
            $coming === null || $coming < 1 => null,
            $anyHere => GuestWords::guests($guestsHere ?? 0).' here',
            default => GuestWords::guests($coming),
        };

        return [
            'here' => $here === null ? $session->checkedInCount : count($here),
            'of' => $lines === null ? $session->registeredCount : count($lines),
            'guests' => $guests,
            'waiting' => $lines === null ? 0 : count(array_filter($lines, static fn (RosterLine $line): bool => $line->waiting())),
            'completed' => $lines === null ? 0 : count(array_filter($lines, static fn (RosterLine $line): bool => $line->completed)),
            'times' => $times,
            'submitted' => $session->attendanceSubmittedAt === null ? null : ($lines === null ? '' : RosterActions::counts($lines)),
        ];
    }

    /**
     * The roster in groups, each with its heading and the rows the page gives for its people, by name, in the
     * order the class's stage gives, the group the instructor works next first, and each drawn only where it
     * has anyone. Before check-in opens: Registered, everyone. At the door: Waiting to sign
     * ({@see RosterLine::waiting()}), Not here yet, a person who arrived with nothing left to sign among them,
     * Here, and Did not come, the people marked no-shows. While the class runs and once it has ended: Here,
     * Waiting to sign, Not here yet, Did not come. Once attendance is submitted: Here and Did not come.
     *
     * @param  list<RosterLine>  $lines  The roster.
     * @param  TeachingStage  $stage  Where the class stands.
     * @param  \Closure(RosterLine): array<string, mixed>  $row  What one row is given.
     * @return list<array{heading: string, testid: string, rows: list<array<string, mixed>>}>
     */
    public static function groups(array $lines, TeachingStage $stage, \Closure $row): array
    {
        $here = static fn (RosterLine $line): bool => $line->checkedInAt !== null;
        $waiting = static fn (RosterLine $line): bool => $line->waiting();
        $absent = static fn (RosterLine $line): bool => ! $here($line) && ! $waiting($line) && $line->noShow;
        $coming = static fn (RosterLine $line): bool => ! $here($line) && ! $waiting($line) && ! $line->noShow;
        $named = [
            'here' => ['Here', 'here', $here],
            'waiting' => ['Waiting to sign', 'waiting', $waiting],
            'coming' => ['Not here yet', 'notHereYet', $coming],
            'absent' => ['Did not come', 'didNotCome', $absent],
        ];
        $sorted = match ($stage) {
            TeachingStage::Before => [['Registered', 'registered', static fn (RosterLine $line): bool => true]],
            TeachingStage::AtTheDoor => [$named['waiting'], $named['coming'], $named['here'], $named['absent']],
            TeachingStage::InProgress, TeachingStage::Ended => [$named['here'], $named['waiting'], $named['coming'], $named['absent']],
            TeachingStage::Submitted => [$named['here'], ['Did not come', 'didNotCome', static fn (RosterLine $line): bool => ! $here($line)]],
        };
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
     * What one row of the kit's roster is given: the person's marks, Check in with its key, More, and,
     * where the row offers it ($completes), Mark completed: where the program grants more than one
     * certification, it opens the form that names which were earned, and a row marked completed names
     * those earned where they are fewer than it grants. The stage chooses the button: before check-in opens
     * the row has none and More alone, since nobody is checked in yet; once the class has ended Mark completed
     * is the primary button and Check in is drawn secondary, since arriving now is the exception. The badge of
     * the person's messages opens their thread ({@see ShowTeachingMessages}). Then what the screen gives the row
     * beyond them ({@see RosterScreen::row()}).
     *
     * @param  Request  $request  The request, for the key the row's Check in carries.
     * @param  RosterScreen  $screen  The screen of the class's roster type.
     * @param  Session  $session  The class.
     * @param  RosterLine  $line  The person.
     * @param  bool  $completes  Whether Mark completed is the button of a row here: the class has started and the class grants a certification.
     * @param  ?array{action: string, key: string, permitted: bool, sent: ?string}  $signing  Show code and the line of the newest link, for a person waiting to sign; null for none.
     * @param  TeachingStage  $stage  Where the class stands.
     * @return array<string, mixed>
     */
    private function row(Request $request, RosterScreen $screen, Session $session, RosterLine $line, bool $completes, ?array $signing, TeachingStage $stage): array
    {
        $at = ['sessionId' => $session->id, 'registrationId' => $line->registrationId];
        $granted = $session->grantedCertifications ?? [];
        $before = $stage === TeachingStage::Before;
        $ended = $stage === TeachingStage::Ended;

        return [
            'line' => $line,
            'photo' => $line->photo,
            'photoHref' => $line->photo === null ? null : $this->urls->route('portal.teaching.photo', $at),
            'checkIn' => ! $before && $line->checkedInAt === null && ! $line->waiting() ? $this->urls->route('portal.teaching.checkIn', $at) : null,
            'checkInVariant' => $ended ? 'secondary' : 'primary',
            'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $line->registrationId)),
            'completion' => $completes && ! $before ? $this->urls->route('portal.teaching.completion', $at) : null,
            'completionVariant' => $ended ? 'primary' : 'secondary',
            'completionForm' => $completes && count($granted) > 1 && ! $line->completed ? $this->urls->route('portal.teaching.completion.show', $at) : null,
            'earned' => $line->completed && count($line->earned) < count($granted) ? $line->earned : [],
            'more' => $this->urls->route('portal.teaching.person', $at),
            'messagesHref' => $this->urls->route('portal.teaching.messages', $at),
            'unread' => $line->unreadMessageCount ?? 0,
            'signing' => $before ? null : $signing,
            'sent' => $before ? null : $signing['sent'] ?? null,
            ...$screen->row($session, $line),
        ];
    }

    /**
     * Submit attendance: where it goes, its key, what its button reads, the words that count what is
     * about to be submitted, in the screen's words, and the line that says where a walk-in is still paying.
     *
     * @param  Request  $request  The request, for the form's key.
     * @param  RosterScreen  $screen  The screen of the class's roster type.
     * @param  Session  $session  The class.
     * @param  list<RosterLine>  $lines  The roster.
     * @param  bool  $timed  Whether the class is timed, so submitting also ends it.
     * @param  int  $paying  How many people are paying with a session walk-in code.
     * @return array{action: string, key: string, etag: string, label: string, words: string, paying: ?string, permitted: bool} Submit, with the class's version tag as this card read it, and whether the class says the person may submit its attendance (`maySubmitAttendance`), which is not always whether they may take it.
     */
    private function submit(Request $request, RosterScreen $screen, Session $session, array $lines, bool $timed, int $paying): array
    {
        return [
            'label' => RosterActions::submitLabel($timed),
            'action' => $this->urls->route('portal.teaching.submit', ['sessionId' => $session->id]),
            'key' => $this->keys->forForm($request, RosterActions::SUBMIT_FORM),
            'etag' => RecordTags::forForm($request, RosterActions::SUBMIT_FORM, $session->etag),
            'words' => $screen->counts($lines),
            'paying' => RosterActions::stillPaying($paying),
            'permitted' => $session->yours?->maySubmitAttendance === true,
        ];
    }

    /**
     * The scan panel: where its form sends a code, the answer to the last scan, where there was one, and
     * under an answer that the person is not registered, the form Add a walk-in sends, where the person
     * may make a code; under an answer that the scan came too early, `early`, whether Check in is drawn,
     * which sends the panel's form that confirms the class early (EVT-9).
     *
     * @param  Session  $session  The class.
     * @param  ?array{action: string, key: string}  $make  Add a walk-in; null where the person may make no code.
     * @return array{action: string, answer: ?string, tone: ?ScanTone, offer: ?string, early: bool}
     */
    private function scan(Session $session, ?array $make): array
    {
        $scanned = $this->actions->scanned();

        return [
            'action' => $this->urls->route('portal.teaching.scan', ['sessionId' => $session->id]),
            'answer' => $scanned['answer'] ?? null,
            'tone' => $scanned['tone'] ?? null,
            'offer' => $make !== null && ($scanned['notRegistered'] ?? false) ? self::WALK_IN_FORM : null,
            'early' => $scanned['tooEarly'] ?? false,
        ];
    }

    /**
     * The person's own reimbursement requests on the class, as the card's part draws them under the roster: each
     * with Withdraw beside one that waits.
     *
     * @param  Request  $request  The request, for the version tag a form drew.
     * @param  Session  $session  The class.
     * @param  ReimbursementRequestList|Refusal|null  $listed  The person's requests on it; null where who is calling is not known.
     * @return array{requests: list<array{request: ReimbursementRequest, withdraw: ?string, etag: ?string}>, refused: ?ShownRefusal}
     */
    private function reimbursements(Request $request, Session $session, ReimbursementRequestList|Refusal|null $listed): array
    {
        $requests = [];
        foreach ($listed instanceof ReimbursementRequestList ? $listed->items : [] as $asked) {
            $waits = $asked->state === ReimbursementRequestState::Waiting;
            $requests[] = [
                'request' => $asked,
                'withdraw' => $waits ? $this->urls->route('portal.teaching.reimbursements.withdraw', ['sessionId' => $session->id, 'reimbursementRequestId' => $asked->id]) : null,
                'etag' => $waits ? RecordTags::forForm($request, WithdrawReimbursement::form($asked->id), $asked->etag) : null,
            ];
        }

        return [
            'requests' => $requests,
            'refused' => $listed instanceof Refusal ? ShownRefusal::of($listed) : null,
        ];
    }

    /**
     * What the practice class's card draws above the class: the banner, Start over, its guided tour, where Take
     * the tour opens, whether the tour starts at once, and whether its attendance is submitted, which the card
     * marks for the browser to keep the practice class as done; null for any other class.
     *
     * @param  string  $sessionId  The class.
     * @param  Session  $session  The class as the server answers it.
     * @return ?array{banner: string, startOver: string, tour: Tour, tourAddress: string, tourNow: bool, done: bool}
     */
    private function practice(string $sessionId, Session $session): ?array
    {
        if (! PracticeId::is($sessionId)) {
            return null;
        }

        return [
            'banner' => self::PRACTICE_BANNER,
            'startOver' => $this->urls->route('portal.teaching.practice.startOver', ['sessionId' => $sessionId]),
            'tour' => TeachingCardTour::tour(),
            'tourAddress' => $this->urls->route('portal.teaching.practice.tour', ['sessionId' => $sessionId]),
            'tourNow' => ($this->feedback->kept(self::TOUR_NOW)['now'] ?? null) === '1',
            'done' => $session->attendanceSubmittedAt !== null,
        ];
    }

    /**
     * Where a real class's card offers its guided tour: Take the tour on the practice class; null on the
     * practice class itself, on a roster type that offers no tour, and where no practice class is listed.
     *
     * @param  string  $sessionId  The class.
     * @param  bool  $offered  Whether the class's roster type offers the tour.
     */
    private function tourPage(string $sessionId, bool $offered): ?string
    {
        $practiceId = $offered && ! PracticeId::is($sessionId) ? $this->classes->practiceId() : null;

        return $practiceId === null ? null : $this->urls->route('portal.teaching.practice.tour', ['sessionId' => $practiceId]);
    }
}
