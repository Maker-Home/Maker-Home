<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PracticeClass;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The presses of the practice class's card that are not a row's (docs/design.md POR-21, POR-12, EVT-9,
 * EVT-40, INS-2), each a form the real card sends, under `portal/teaching/practice`: Scan a code; Start
 * class; Add a walk-in, New code and Close; Close of the code to sign (AGR-6); Submit attendance and end class, after which the card is drawn
 * as submitted; Start over; and Take the tour, which sets the class for the guided tour (POR-21).
 * Each changes the practice class in the session and calls nothing; no code is read.
 */
final readonly class PracticePresses
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  UrlGenerator  $urls  The card's address.
     * @param  FormOutcome  $outcome  Back to the card, drawn again.
     * @param  Request  $request  The press.
     */
    public function __construct(
        private PracticeClass $practice,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private Request $request,
    ) {}

    /**
     * Scan a code: the next answer.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function scan(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->scan();

        return $this->card();
    }

    /**
     * Start class.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function start(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->start();

        return $this->card();
    }

    /**
     * Add a walk-in, or New code.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function makeWalkIn(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->makeWalkIn();

        return $this->card();
    }

    /**
     * Close of the code panel.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function closeWalkIn(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->closeWalkIn();

        return $this->card();
    }

    /**
     * Close of the code to sign.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function closeSigningCode(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->closeSigningCode();

        return $this->card();
    }

    /**
     * Submit attendance and end class: back to the card, drawn as submitted.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function submit(): RedirectResponse
    {
        $this->practice->ensureOffered();

        $this->practice->submit();

        return $this->card();
    }

    /**
     * Start over.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function startOver(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->startOver();

        return $this->card();
    }

    /**
     * Take the tour: the practice class in the state the guided tour needs, and back to the card, which
     * starts the tour. It is a GET, since a real class's card leads here by a link (the offer and Take
     * the tour in its head); like opening the card, it changes only the made-up class in the session.
     *
     * @throws NotFoundHttpException For a person to whom teaching is not offered.
     */
    public function tour(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->prepareTour();

        return $this->card();
    }

    /**
     * Back to the practice card.
     */
    private function card(): RedirectResponse
    {
        return $this->outcome->shown($this->request, $this->urls->route('portal.teaching.practice.card'), ShowTeachingCard::ROSTER);
    }
}
