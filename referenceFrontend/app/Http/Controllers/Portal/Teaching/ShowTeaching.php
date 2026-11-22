<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\PortalPerson;
use App\Services\Portal\PracticeClass;
use App\Services\Portal\TeachingBoard;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching`: the classes the person teaches (docs/design.md POR-12, EVT-11), today's first,
 * then by the next meeting ({@see TeachingClasses::classes()}). Each is one link to its roster, with its
 * title, when its next meeting is (or its last, where all are over), where, and how many are registered
 * and checked in. With none, it says so. Once attendance is submitted the roster comes back here, which
 * says so once. To a person who may schedule a class of a course they teach, the page offers Schedule a
 * class ({@see ShowScheduleClass}, EVT-11). To a teacher its head links to Your pay ({@see Pay\ShowPay},
 * INS-7). Reading it drops the secret of an event walk-in code kept past
 * the moment it runs out ({@see TeachingWalkIns::dropRunOut()}).
 *
 * To a person the Teaching entry is offered to, where the list was read, the practice class
 * ({@see PracticeClass}, POR-21) is one more row, drawn first, and the only one where they teach nothing;
 * once practice attendance is submitted the page says so once, with the mark public/assets/portal/practice.js
 * reads to keep that it was done.
 *
 * Under Classes stand the instructor's two cards ({@see TeachingBoard}, EVT-18, CERT-11): "Classes that
 * need a teacher", each row with Offer to teach ({@see ShowOfferToTeach}) or, where the person's offer is
 * open, "You offered" and Withdraw ({@see WithdrawTeachingOffer}); and "Courses you teach", each with Mark
 * active or Mark not active ({@see ChangeActive}). A refusal of one of those presses is drawn at the top of
 * the page, in the server's words.
 *
 * Teaching is for every person signed in (EVT-41). A teacher is a person the Teaching entry is offered to
 * ({@see TeachingClasses::offered()}), or one whose list of courses holds any. A person who is not is shown,
 * in place of Classes, the practice class and the instructor's cards, the organization's words about
 * teaching where it wrote them. Every person is then shown Interested in teaching a course in the head
 * ({@see ShowApplyToTeach}), "Courses that need teachers", with Mark active where it applies, and, where
 * they have an open application, "Your
 * applications", each with Withdraw ({@see WithdrawInstructorApplication}), whose refusal is drawn at the
 * top as well.
 */
final readonly class ShowTeaching
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Teaching';

    /** The part the instructor's cards are drawn in, which each of their presses and forms redraws in place. */
    public const string BOARD = 'teachingBoard';

    /**
     * @param  TeachingClasses  $classes  The classes the person teaches.
     * @param  PortalPerson  $person  Who is signed in, and whether they may schedule a class.
     * @param  UrlGenerator  $urls  The page that schedules one.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  TeachingWalkIns  $walkIns  The event walk-in codes this person keeps.
     * @param  PracticeClass  $practice  The practice class, and whether its attendance was just submitted.
     * @param  TeachingBoard  $board  The instructor's cards: what needs a teacher, and the courses they teach.
     */
    public function __construct(
        private TeachingClasses $classes,
        private PortalPerson $person,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
        private TeachingWalkIns $walkIns,
        private PracticeClass $practice,
        private TeachingBoard $board,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->walkIns->dropRunOut();
        $classes = $this->classes->classes();
        $faults = FormFaults::fromSession($this->session);
        $cards = $this->board->cards();
        $teacher = TeachingClasses::offered($this->person) || is_array($cards['courses']);
        $needed = $this->board->coursesNeedingTeachers();
        $applications = $this->board->applications();

        return new Response($this->views->make('portal.teaching.index', [
            'classes' => is_array($classes) ? $classes : [],
            'refused' => is_array($classes) ? null : $classes,
            'schedule' => TeachingClasses::schedules($this->person) ? $this->urls->route('portal.teaching.schedule') : null,
            'pay' => $teacher ? $this->urls->route('portal.teaching.pay') : null,
            'faults' => $faults,
            'pressRefused' => $faults->refusalFor(WithdrawTeachingOffer::FORM) ?? $faults->refusalFor(ChangeActive::FORM) ?? $faults->refusalFor(WithdrawInstructorApplication::FORM),
            'teacher' => $teacher,
            'about' => $teacher ? [] : $this->board->aboutTeaching(),
            'needs' => $teacher ? $cards['needs'] : null,
            'taught' => $teacher ? $cards['courses'] : null,
            'needed' => $needed,
            'applications' => $applications === [] ? null : $applications,
            'practice' => is_array($classes) && TeachingClasses::offered($this->person) ? $this->urls->route('portal.teaching.practice.card') : null,
            'practiceDone' => $this->practice->takeDone() ? PracticeClass::DONE : null,
        ])->render());
    }
}
