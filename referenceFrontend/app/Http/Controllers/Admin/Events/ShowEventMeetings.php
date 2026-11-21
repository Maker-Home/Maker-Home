<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Events\EventChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/meetings`: the one form for an event's times and place (setEventMeetings,
 * docs/design.md EVT-15, EVT-8, EVT-29): each meeting it has, which can be moved or removed, a few empty
 * rows for more, its place as an area, online or a line of words for somewhere else, and for a published
 * event the reason for the move, which people read on the calendar. Each time is shown and typed where
 * the organization is ({@see App\Services\Admin\OrganizationTime}). The areas offered are those in use
 * now, and the area the event holds already even when it was retired since.
 */
final readonly class ShowEventMeetings
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventChoices  $choices  The areas to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(string $eventId): Response
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Times and location');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', 'Times and location');
        }

        return new Response($this->views->make('admin.events.meetings', [
            'event' => $event,
            'areas' => $this->choices->areas(),
            'newRows' => EventInput::NEW_ROWS,
        ])->render());
    }
}
