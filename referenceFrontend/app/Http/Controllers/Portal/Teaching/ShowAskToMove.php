<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\AreaSummary;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\ClassSchedulingOptions;
use App\ApiClient\CurrentToken;
use App\ApiClient\EventPlaceType;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\MeetingChoice;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/{eventId}/changeRequests/move`: Ask to move, the form an instructor asks for a
 * class they teach to be moved with (docs/design.md EVT-11, POR-12), a page of its own that opens in the
 * modal. For each meeting its date, start time and end time, filled with what stands, in the organization's
 * time zone; Area, a choice among the areas a class may be held in, the present one chosen; Reason; and
 * Send request ({@see RequestChange}). The areas are those `readClassScheduling` gives a person who may
 * schedule a class; for anyone else no read gives them, and the form asks the times and the reason alone.
 * A refusal comes back in the server's words, at its field, with what was typed kept.
 */
final readonly class ShowAskToMove
{
    /** The page's title. */
    public const string TITLE = 'Ask to move';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in, and whether they may schedule a class.
     * @param  PortalAnswers  $answers  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', self::TITLE);
        }
        $zone = $this->organization->zone();

        return new Response($this->views->make('portal.teaching.askToMove', [
            'event' => $event,
            'rows' => array_map(static fn (CalendarMeeting $meeting): array => [
                'id' => $meeting->id,
                'date' => $meeting->startsAt->setTimezone($zone)->format('Y-m-d'),
                'startTime' => $meeting->startsAt->setTimezone($zone)->format('H:i'),
                'endTime' => $meeting->endsAt->setTimezone($zone)->format('H:i'),
            ], MeetingChoice::ordered($event->meetings)),
            'areas' => $this->areas($event),
            'areaNow' => self::areaOf($event),
            'faults' => FormFaults::fromSession($this->session),
            'form' => RequestChange::MOVE_FORM,
            'action' => $this->urls->route('portal.teaching.changeRequests.send', ['eventId' => $event->id]),
            'back' => $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            'idempotencyKey' => $this->keys->forForm($request, RequestChange::MOVE_FORM),
        ])->render());
    }

    /**
     * The areas the class may be held in, the present one among them where it was retired since; empty
     * where no read gives them to this person.
     *
     * @param  CalendarEvent  $event  The class.
     * @return list<array{id: string, name: string}>
     */
    private function areas(CalendarEvent $event): array
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken || ! $token->schedulesClasses) {
            return [];
        }
        $options = $this->api->readClassScheduling($token->personId);
        if (! $options instanceof ClassSchedulingOptions || $options->areas === []) {
            return [];
        }
        $areas = array_map(static fn (AreaSummary $area): array => ['id' => $area->id, 'name' => $area->name], $options->areas);
        $present = $event->place?->type === EventPlaceType::Area ? $event->place->area : null;
        if ($present !== null && ! in_array($present->id, array_column($areas, 'id'), true)) {
            array_unshift($areas, ['id' => $present->id, 'name' => $present->name]);
        }

        return $areas;
    }

    /**
     * The area the class is held in now; empty where it is held elsewhere or nowhere yet.
     *
     * @param  CalendarEvent  $event  The class.
     */
    public static function areaOf(CalendarEvent $event): string
    {
        return $event->place?->type === EventPlaceType::Area ? ($event->place->area->id ?? '') : '';
    }
}
