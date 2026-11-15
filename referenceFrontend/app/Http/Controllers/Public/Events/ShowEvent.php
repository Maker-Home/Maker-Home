<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /events/{eventId}`: one event's own page (docs/design.md EVT-2, EVT-12, EVT-28), from readEvent,
 * drawn as one <x-event-panel> that public/assets/modal.js shows over the calendar when a line of it is
 * pressed, and that stands as a page of its own when opened by its address, with script off too. A
 * visitor sees it in the public layout, a person signed in in the member's.
 *
 * Across the top: the first mark, the title, the description as plain text, the facts, what it asks in
 * the server's words, and a move or a canceling. Under it, for a visitor where people register here, the
 * two sides: the nonmember's price, and the member's price with the frontend's own sign-in form, which
 * comes back to this page (SEC-16, SEC-19). For a person signed in, one side with the price the server
 * says they pay. Neither side offers a field or a button for registering: no operation takes a
 * registration yet, and each says so in one sentence ({@see EventPanel}).
 *
 * Opened by its address, the page draws the calendar under the panel, the span and filters `/events`
 * would show for the same address, so a shared link opens the event over the calendar it belongs to
 * (App\Services\Calendar\CalendarFeed); fetched for the modal, over a calendar already drawn, it reads
 * no calendar.
 *
 * A draft, a private event and an id that names nothing are the not-found page, alike. An event for
 * members asked for by a caller outside its audience draws the server's sentence and, for a visitor, the
 * sign-in form, and nothing of the event. Any other refusal is drawn in the server's words.
 */
final readonly class ShowEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalPerson  $person  The signed-in person's own record, for their name.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  CalendarFeed  $calendar  The calendar drawn under the panel.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private CalendarFeed $calendar,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request: its query asks the calendar under the panel for a view,
     *                            a month and a filter, and the modal's header says no calendar is drawn.
     * @param  string  $eventId  The event's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such event to give this caller.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $answer = $this->api->readEvent($eventId);
        $signedIn = $this->session->isSignedIn();
        $page = [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
            'here' => $this->urls->route('events.event', ['eventId' => $eventId], false),
        ];
        if ($answer instanceof Refusal) {
            $shown = $this->refusals->forPerson($answer, 'readEvent');

            return match ($shown->knownCode()) {
                RefusalCode::NotFound => throw new NotFoundHttpException,
                RefusalCode::AudienceExcludes => new Response($this->views->make('public.events.members', [...$page, 'refusal' => $shown])->render(), 403),
                default => new Response($this->views->make('public.events.refused', [...$page, 'refusal' => $shown])->render(), AdminAnswers::statusOf($shown)),
            };
        }
        $record = $signedIn ? $this->person->record() : null;

        return new Response($this->views->make('public.events.show', [
            ...$page,
            'event' => $answer,
            'panel' => EventPanel::of($answer, $this->organization->zone()),
            'personName' => $record instanceof Person ? $record->name : null,
            'calendar' => $request->headers->has(AnswerModal::HEADER) ? null : $this->calendar->shown($request->query(), $this->urls->route('events')),
        ])->render());
    }
}
