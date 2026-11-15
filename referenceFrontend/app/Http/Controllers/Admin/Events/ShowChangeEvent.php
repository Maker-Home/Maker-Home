<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Events\EventChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/edit`: the form that changes an event's facts (changeEvent, docs/design.md
 * W-39 step 5): its title, text, categories, course, who it is for, how a person comes, its prices and
 * seats, and whether it asks the waiver, drawn with what the server holds now. Its times and its place
 * are another form's, the one writer of them. A published event is not offered private. The form
 * carries the values it was drawn with, so only what is typed otherwise is sent ({@see EventInput}).
 */
final readonly class ShowChangeEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventChoices  $choices  The categories and courses to choose from.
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
        $event = $this->api->readManagedEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readManagedEvent', 'Change the event');
        }

        return new Response($this->views->make('admin.events.edit', [
            'managed' => $event,
            'event' => $event->event,
            'categories' => $this->choices->categories(),
            'courses' => $this->choices->courses(),
        ])->render());
    }
}
