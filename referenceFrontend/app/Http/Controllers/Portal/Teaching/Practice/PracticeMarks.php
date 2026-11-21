<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\Services\Events\RosterActions;
use App\Services\Events\RosterSheet;
use App\Services\Portal\PracticeClass;
use App\Services\Portal\TeachingSignatureRequests;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The marks of a row of the practice class's roster (docs/design.md POR-21, POR-12, EVT-9, EVT-10), each a
 * form the real row and the person's sheet send, under `portal/teaching/practice/people/{person}`: the
 * sheet itself, which More opens ({@see RosterSheet}); Check in and its Undo; Late, Left early and how
 * many guests came; No-show and its Undo; Mark completed and its Undo; Show code to sign and Email the link,
 * which make and send nothing ({@see self::requestSignature()}); and, on the practice class alone,
 * the press on the sheet of a person waiting on the waiver that stands for them signing it on their phone.
 * Each changes the practice class in the session and comes back to its card; none calls the API.
 */
final readonly class PracticeMarks
{
    /**
    /** What the press that stands for a person signing the waiver reads. */
    public const string SIGNED = 'They signed it';

    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  UrlGenerator  $urls  The card's address.
     * @param  RosterSheet  $sheet  The person's sheet.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PracticeClass $practice,
        private UrlGenerator $urls,
        private RosterSheet $sheet,
        private Factory $views,
    ) {}

    /**
     * The person's sheet, as the real one is drawn, with the press that stands for signing the waiver
     * while they wait on it.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function sheet(string $person): Response
    {
        $id = $this->onRoster($person);
        $line = null;
        foreach ($this->practice->lines() as $candidate) {
            if ($candidate->registrationId === $id) {
                $line = $candidate;
            }
        }
        if ($line === null) {
            throw new NotFoundHttpException('The practice class has no such person.');
        }
        $at = ['person' => $id];
        $open = $this->practice->submittedAt() === null;
        $sheet = $this->sheet->of($line, $line->checkInId === null ? null : $this->urls->route('portal.teaching.practice.checkIn', $at), $this->urls->route('portal.teaching.practice.noShow', $at), $open, $open, $this->urls->route('portal.teaching.practice.card'));
        $email = $open ? $this->sheet->email($line, $this->urls->route('portal.teaching.practice.signatureRequests', $at), static fn (string $form): string => '', true, new FormFaults) : null;
        if ($open && $line->checkedInAt === null && $line->arrived) {
            $sheet['acts'][] = ['words' => self::SIGNED, 'action' => $this->urls->route('portal.teaching.practice.waiver', $at), 'method' => 'PUT', 'fields' => [], 'testid' => 'Signed'];
        }

        return new Response($this->views->make('events.rosterPerson', [
            'layout' => 'layouts.portal',
            'title' => $line->name,
            'back' => $sheet['back'],
            'readRefused' => null,
            'sheet' => [...$sheet, 'email' => $email],
        ])->render());
    }

    /**
     * Check in.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function checkIn(string $person): RedirectResponse
    {
        $this->practice->checkIn($this->onRoster($person));

        return $this->card();
    }

    /**
     * The press that stands for a person signing the waiver on their phone.
     *
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function signWaiver(string $person): RedirectResponse
    {
        $this->practice->signWaiver($this->onRoster($person));

        return $this->card();
    }

    /**
     * Show code to sign and New code, or Send of Email the link, as the form says: nothing is made or sent.
     *
     * @param  Request  $request  The form.
     * @param  string  $person  The person.
     *
     * @throws NotFoundHttpException For a person not on the roster.
     */
    public function requestSignature(Request $request, string $person): RedirectResponse
    {
        $id = $this->onRoster($person);
        if (FormInput::sent($request, TeachingSignatureRequests::DELIVERY) === 'email') {
            $this->practice->sendLink($id, FormInput::filled($request, TeachingSignatureRequests::EMAIL) !== null);
        } else {
            $this->practice->showSigningCode($id);
        }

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
     * Late, Left early, and the guests here lowered or raised: each field the form sent. A count of guests
     * sent from the person's sheet goes back to the sheet, as on a real class.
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
        if ($guests !== null && FormInput::sent($request, RosterActions::FROM_SHEET) === '1') {
            return new RedirectResponse($this->urls->route('portal.teaching.practice.person', ['person' => $person]), 303);
        }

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
