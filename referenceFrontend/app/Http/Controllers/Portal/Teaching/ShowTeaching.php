<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Http\Controllers\Portal\Teaching\Pay\ShowPay;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\TeachingBoard;
use App\Services\Portal\TeachingSessions;
use App\Services\Portal\TeachingWalkIns;
use App\Services\Tours\ToursTaken;
use App\Support\Admin\FormFaults;
use App\Support\Portal\TaughtSessionLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching`: the Teaching page (docs/design.md POR-12, EVT-18, EVT-41, CERT-11, INS-7), for every
 * person signed in, an entry of the member's menu after Classes.
 *
 * An instructor is a person to whom the read of who is calling offers teaching
 * ({@see TeachingSessions::offered()}), or one whose list of programs holds any. For an instructor the main
 * column holds, in the order they work: "Sessions you teach", the sessions they teach, today's first, then by
 * when each starts ({@see TeachingSessions::classes()}), each one link to its card, the practice session
 * (EVT-48, POR-21), which the server lists to a person to whom teaching is offered, drawn first, or last and
 * dimmed once the person did it; then the card of {@see TeachingBoard}, "Classes you teach", each class as
 * Teaching or Paused with Pause my teaching or Resume my teaching ({@see ChangeActive}) and Edit the class,
 * and under it each open offer of the person's to teach it with Withdraw ({@see WithdrawTeachingOffer},
 * EVT-18). The head offers Your pay ({@see ShowPay}, INS-7), Schedule a session to a person who may schedule
 * one of a class they teach ({@see ShowScheduleSession}, EVT-11), and Interested in teaching a class
 * ({@see ShowApplyToTeach}).
 *
 * For everyone else the main column holds the organization's About teaching, Markdown drawn as a
 * document's text is ({@see TeachingBoard::aboutTeaching()}), where it wrote some, and under it the one
 * button Interested in teaching a class. Either way the side holds "Your applications", each open
 * application to teach with Withdraw ({@see WithdrawInstructorApplication}). Interested in teaching a class
 * is drawn for every person whose own record can be read: it is where they apply to teach a class or offer
 * to teach what needs a teacher (EVT-18, EVT-41).
 *
 * Whether the person did the practice session is what their app data holds ({@see ToursTaken::practiceDone()}),
 * and public/assets/portal/practice.js goes by the browser's own note beside it. Reading the page drops
 * the secret of a session walk-in code kept past the moment it runs out ({@see TeachingWalkIns::dropRunOut()}).
 *
 * Every press and form of teaching acts in place (public/assets/parts.js) and redraws the parts of teaching
 * ({@see self::BOARD}), with its refusal drawn in them.
 */
final readonly class ShowTeaching
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Teaching';

    /** The parts each press and form of teaching redraws: the instructor's card and "Your applications", each with its refusal. */
    public const string BOARD = 'teachingBoard teachingApplications';

    /**
     * @param  PortalPerson  $person  Who is signed in, and whether they teach or may schedule a session.
     * @param  UrlGenerator  $urls  The forms and the pages of teaching.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  TeachingSessions  $sessions  The sessions the person teaches.
     * @param  TeachingWalkIns  $walkIns  The session walk-in codes this person keeps.
     * @param  TeachingBoard  $board  The classes they teach with their open offers, their applications, and the words about teaching.
     */
    public function __construct(
        private PortalPerson $person,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
        private TeachingSessions $sessions,
        private TeachingWalkIns $walkIns,
        private TeachingBoard $board,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->walkIns->dropRunOut();
        // The board asks who is calling first, alone; then its reads go with the sessions the person teaches.
        $this->board->ask();
        $taught = $this->sessions->classes();
        $cards = $this->board->cards();
        $teacher = TeachingSessions::offered($this->person) || is_array($cards['programs']);
        $applications = $this->board->applications();
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('portal.teaching.index', [
            'teacher' => $teacher,
            'sessions' => is_array($taught) ? array_values(array_filter($taught, static fn (TaughtSessionLine $line): bool => ! $line->practice)) : [],
            'sessionsRefused' => is_array($taught) ? null : $taught,
            'practice' => is_array($taught) ? array_values(array_filter($taught, static fn (TaughtSessionLine $line): bool => $line->practice))[0] ?? null : null,
            'schedule' => TeachingSessions::schedules($this->person) ? $this->urls->route('portal.teaching.sessions.new') : null,
            'pay' => $teacher ? $this->urls->route('portal.teaching.pay') : null,
            'apply' => $applications === null ? null : $this->urls->route('portal.teaching.applications.new'),
            'pressRefused' => $faults->refusalFor(WithdrawTeachingOffer::FORM) ?? $faults->refusalFor(ChangeActive::FORM),
            'applicationRefused' => $faults->refusalFor(WithdrawInstructorApplication::FORM),
            'about' => $teacher ? null : $this->board->aboutTeaching(),
            'offersRefused' => $teacher ? $cards['offersRefused'] : null,
            'taught' => $teacher ? $cards['programs'] : null,
            'applications' => $applications === [] ? null : $applications,
        ])->render());
    }
}
