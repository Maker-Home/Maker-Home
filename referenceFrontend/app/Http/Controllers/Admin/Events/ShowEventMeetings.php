<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Events\EventChoices;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/meetings`: the one form for an event's times, place and how it repeats
 * (setEventMeetings and repeatEvent, docs/design.md EVT-15, EVT-8, EVT-29; {@see SetEventMeetings}):
 * each meeting it has, which can be moved or removed, a few empty rows for more, how it repeats, its
 * place as an area, online or a line of words for somewhere else, and for a published event the reason
 * for a move, which people read on the calendar. Each time is shown and typed where the organization is
 * ({@see App\Services\Admin\OrganizationTime}). The areas offered are those in use now, and the area the
 * event holds already even when it was retired since. The form carries the idempotency key its repeat is
 * sent with.
 *
 * Drawn after a Save whose times were saved and whose repeat was refused, or after a new event's repeat
 * was refused, it says so above the form ({@see SetEventMeetings::SAVED}), with what the new event's
 * page would have said of its picture or tax classes not saved.
 */
final readonly class ShowEventMeetings
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventChoices  $choices  The areas to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The key the repeat is sent with.
     * @param  AdminFeedback  $feedback  What the last Save left to say.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private Factory $views,
        private IdempotencyKeys $keys,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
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
            'idempotencyKey' => $this->keys->forForm($request, SetEventMeetings::FORM),
            'saved' => $this->feedback->kept(SetEventMeetings::SAVED)['words'] ?? null,
            'notSaved' => array_values(array_filter([EventPictureInput::notSaved($this->feedback), EventTaxClasses::notSaved($this->feedback)], is_string(...))),
        ])->render());
    }
}
