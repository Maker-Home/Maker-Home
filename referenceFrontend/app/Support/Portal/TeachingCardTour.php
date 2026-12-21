<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Http\Controllers\Portal\Teaching\Practice\PracticeResets;
use App\Support\Tours\Tour;
use App\Support\Tours\TourStep;

/**
 * The guided tour of the instructor's card (docs/design.md POR-21, POR-12), in the card's order. It runs
 * on the practice class alone (EVT-48), never over a real class: the practice class's card draws it, and Take
 * the tour first has the server put the class in the one state in which every step's control is on the page
 * ({@see PracticeResets::tour()}). A real class's card offers it once, and then keeps a link to it.
 * Each step names a control of the card by its `data-mh-tour-target`; the first stands in the middle of
 * the page.
 *
 * Scan, Walk-in and Show code open their panels in the kit's modal, so the steps of the scan, of the
 * walk-in and of its code light the bar's Scan and Walk-in, which name the steps they stand for, and say
 * what each opens.
 */
final readonly class TeachingCardTour
{
    /** The tour's name, as the browser keeps it. */
    public const string NAME = 'teachingCard';

    /** The tour's version. */
    public const int VERSION = 1;

    /** The words of the notice on a real class's card that offers the tour. */
    public const string OFFER = 'First time here? Take the tour on a practice class.';

    /**
     * The tour, as the practice card draws it and a real class's card names it.
     */
    public static function tour(): Tour
    {
        return new Tour(self::NAME, self::VERSION, [
            new TourStep(null, 'Practice class', 'This is a practice class. Nothing you press here is saved, charged or sent.'),
            new TourStep('classSummary', 'Who is here', 'How many people are here, the guests with them, and anyone still waiting for a signature.'),
            new TourStep('startTimeEntry', 'Start class', 'Only on a class paid by the hours taught. Press it when you start.'),
            new TourStep('scanPanel', 'Scan a code', "Scan opens the camera. Scan each person's badge or pass as they arrive, and the answer shows there."),
            new TourStep('addWalkIn', 'Add a walk-in', 'A walk-in is a person at the door who is not on the roster. You can let them in even if the class is full or has started.'),
            new TourStep('walkInCode', "The walk-in's code", 'Walk-in opens their code. They scan it with their own phone, then register and pay there. You take no money. One code is for one person and the people they register with them, and lasts ten minutes.'),
            new TourStep('checkIn', 'Check in', 'Or press Check in beside a name.'),
            new TourStep('waitingGroup', 'Waiting for a signature', 'A person who has something left to sign waits here after you check them in. Show them a code to sign on their phone, or email them the link.'),
            new TourStep('signingCode', 'Show code to sign', 'Show code opens their code to sign. They scan it with their own phone and sign there. Or send the link to their email from the three dots.'),
            new TourStep('rowMore', 'More', 'Late, Left early, No-show, the guests who came, and Undo for each.'),
            new TourStep('hereGroup', 'Here', 'Everyone who is checked in.'),
            new TourStep('markCompleted', 'Mark completed', 'Once the class has started, mark each person who passed. They get the certification when you submit attendance.'),
            new TourStep('submitAttendance', 'Submit attendance and end class', "Press this when the class is over. You can't submit while a walk-in is still paying."),
            new TourStep('askForChange', 'Ask to move, Ask to cancel', 'Once somebody is signed up, an admin approves a move or a cancel. Before that, you do it yourself.'),
        ]);
    }
}
