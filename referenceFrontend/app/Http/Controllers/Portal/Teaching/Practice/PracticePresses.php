<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Services\Events\EarlyCheckIns;
use App\Services\Portal\PracticeClass;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The presses of the practice class's card that are not a row's (docs/design.md POR-21, POR-12, EVT-9,
 * EVT-40, INS-2), each a form the real card sends, under `portal/teaching/practice`: Scan a code, and the
 * scan panel's Check in under an answer too early; Start class, and its confirm box; Add a walk-in, New
 * code and Close; Submit attendance and end class, which leads to the list once taken; and Start over.
 * Each changes the practice class in the session and calls nothing; no code is read.
 */
final readonly class PracticePresses
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  UrlGenerator  $urls  The card's address and the list's.
     */
    public function __construct(
        private PracticeClass $practice,
        private UrlGenerator $urls,
    ) {}

    /**
     * Scan a code: the next answer, or the confirmation of the meeting from the panel's Check in.
     *
     * @param  Request  $request  The form.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function scan(Request $request): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->scan(EarlyCheckIns::confirming($request));

        return $this->card();
    }

    /**
     * Start class, or its confirm box.
     *
     * @param  Request  $request  The form.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function start(Request $request): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->start(EarlyCheckIns::confirming($request));

        return $this->card();
    }

    /**
     * Add a walk-in, or New code.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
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
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function closeWalkIn(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->closeWalkIn();

        return $this->card();
    }

    /**
     * Submit attendance and end class: to the list once taken, and back to the card with the refusal at
     * its top where it is not.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function submit(): RedirectResponse
    {
        $this->practice->ensureOffered();

        return $this->practice->submit() ? new RedirectResponse($this->urls->route('portal.teaching'), 303) : $this->card();
    }

    /**
     * Start over.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function startOver(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->startOver();

        return $this->card();
    }

    /**
     * Back to the practice card.
     */
    private function card(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('portal.teaching.practice.card'), 303);
    }
}
