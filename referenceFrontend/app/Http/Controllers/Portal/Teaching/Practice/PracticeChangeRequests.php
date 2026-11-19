<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\ApiClient\EventChangeRequestType;
use App\Http\Controllers\Portal\Teaching\RequestChange;
use App\Http\Controllers\Portal\Teaching\ShowAskToCancel;
use App\Http\Controllers\Portal\Teaching\ShowAskToMove;
use App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PracticeClass;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ask to move and Ask to cancel on the practice class (docs/design.md POR-21, EVT-11): the real forms'
 * pages, `portal.teaching.askToMove` with the meeting's date and times and no list of areas, since none
 * is read from the API, and `portal.teaching.askToCancel`; Send request, which keeps the request in the
 * session as waiting, with its reason, so the card draws the notice with Withdraw; and Withdraw. Each
 * comes back to the card with the real card's sentence.
 */
final readonly class PracticeChangeRequests
{
    /**
     * @param  PracticeClass  $practice  The practice class.
     * @param  OrganizationTime  $organization  The time zone the meeting's times are shown in.
     * @param  UrlGenerator  $urls  The forms' address and the card's.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PracticeClass $practice,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Ask to move.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function move(): Response
    {
        $this->practice->ensureOffered();
        $meeting = $this->practice->meeting();
        $zone = $this->organization->zone();

        return new Response($this->views->make('portal.teaching.askToMove', [
            ...$this->form(RequestChange::MOVE_FORM),
            'title' => ShowAskToMove::TITLE,
            'rows' => [[
                'id' => $meeting->id,
                'date' => $meeting->startsAt->setTimezone($zone)->format('Y-m-d'),
                'startTime' => $meeting->startsAt->setTimezone($zone)->format('H:i'),
                'endTime' => $meeting->endsAt->setTimezone($zone)->format('H:i'),
                'endShown' => null,
            ]],
            'areas' => [],
            'areaNow' => '',
        ])->render());
    }

    /**
     * Ask to cancel.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function cancel(): Response
    {
        $this->practice->ensureOffered();

        return new Response($this->views->make('portal.teaching.askToCancel', [
            ...$this->form(RequestChange::CANCEL_FORM),
            'title' => ShowAskToCancel::TITLE,
        ])->render());
    }

    /**
     * Send request: the request waits, with its type and its reason.
     *
     * @param  Request  $request  The form.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function send(Request $request): RedirectResponse
    {
        $this->practice->ensureOffered();
        $type = FormInput::text($request, 'type') === EventChangeRequestType::Cancel->value ? EventChangeRequestType::Cancel : EventChangeRequestType::Move;
        $this->practice->request($type, FormInput::text($request, 'reason'), RequestChange::SENT);

        return $this->card();
    }

    /**
     * Withdraw.
     *
     * @throws NotFoundHttpException For a person the Teaching entry is not offered to.
     */
    public function withdraw(): RedirectResponse
    {
        $this->practice->ensureOffered();
        $this->practice->withdraw(WithdrawChangeRequest::WITHDRAWN);

        return $this->card();
    }

    /**
     * What both forms are given: the class, where the form goes and the way back.
     *
     * @param  string  $form  The form's name.
     * @return array<string, mixed>
     */
    private function form(string $form): array
    {
        return [
            'event' => $this->practice->event(),
            'save' => 'Send request',
            'atOnce' => false,
            'faults' => new FormFaults,
            'form' => $form,
            'action' => $this->urls->route('portal.teaching.practice.changeRequests.send'),
            'back' => $this->urls->route('portal.teaching.practice.card'),
            'idempotencyKey' => '',
        ];
    }

    /**
     * Back to the practice card.
     */
    private function card(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('portal.teaching.practice.card'), 303);
    }
}
