<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Services\Events\EarlyCheckIns;
use App\Services\Events\RosterActions;
use App\Services\Portal\PracticeClass;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The marks of a row of the practice class's roster (docs/design.md POR-21, POR-12, EVT-9, EVT-10), each a
 * form the real row sends, under `portal/teaching/practice/people/{person}`: Check in, with the confirm
 * box's confirmation where it was too early, and its Undo; Late, Left early and how many guests came; No-show
 * and its Undo; Mark completed and its Undo. Each changes the practice class in the session and comes back
 * to its card; none calls the API.
 */
final readonly class PracticeMarks
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  UrlGenerator  $urls  The card's address.
     */
    public function __construct(
        private PracticeClass $practice,
        private UrlGenerator $urls,
    ) {}

    /**
     * Check in.
     *
     * @param  Request  $request  The form, which may be the confirm box's.
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function checkIn(Request $request, string $person): RedirectResponse
    {
        $this->practice->checkIn($this->onRoster($person), EarlyCheckIns::confirming($request));

        return $this->card();
    }

    /**
     * Undo of Check in.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function removeCheckIn(string $person): RedirectResponse
    {
        $this->practice->removeCheckIn($this->onRoster($person));

        return $this->card();
    }

    /**
     * Late, Left early, and the guests here lowered or raised: each field the form sent.
     *
     * @param  Request  $request  The form.
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function changeCheckIn(Request $request, string $person): RedirectResponse
    {
        $guests = FormInput::sent($request, RosterActions::GUESTS_PRESENT);
        $this->practice->changeCheckIn(
            $this->onRoster($person),
            self::toggle($request, RosterActions::LATE),
            self::toggle($request, RosterActions::LEFT_EARLY),
            $guests === null ? null : FormInput::wholeNumberOf($guests),
        );

        return $this->card();
    }

    /**
     * No-show.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function markNoShow(string $person): RedirectResponse
    {
        $this->practice->noShow($this->onRoster($person), true);

        return $this->card();
    }

    /**
     * Undo of No-show.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function clearNoShow(string $person): RedirectResponse
    {
        $this->practice->noShow($this->onRoster($person), false);

        return $this->card();
    }

    /**
     * Mark completed.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function markCompleted(string $person): RedirectResponse
    {
        $this->practice->completed($this->onRoster($person), true);

        return $this->card();
    }

    /**
     * Undo of Mark completed.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function clearCompleted(string $person): RedirectResponse
    {
        $this->practice->completed($this->onRoster($person), false);

        return $this->card();
    }

    /**
     * The person, where they are on the practice class's roster.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster, or a person the Teaching entry is not offered to.
     */
    private function onRoster(string $person): string
    {
        $this->practice->ensureOffered();
        if ($this->practice->nameOf($person) === null) {
            throw new NotFoundHttpException('The practice class has no such person.');
        }

        return $person;
    }

    /**
     * A toggle as the row's form sends it: `1` sets it, `0` clears it, and anything else leaves it.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field.
     */
    private static function toggle(Request $request, string $field): ?bool
    {
        return match (FormInput::sent($request, $field)) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    /**
     * Back to the practice card.
     */
    private function card(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('portal.teaching.practice.card'), 303);
    }
}
