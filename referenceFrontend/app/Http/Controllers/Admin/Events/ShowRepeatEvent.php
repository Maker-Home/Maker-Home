<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/repeats/new`: the form that repeats an event as one act (repeatEvent,
 * docs/design.md EVT-15; decision 10 of the events plan): how it repeats, as three plain choices (every so
 * many weeks, each month on the same weekday, each month on the last such weekday), the weeks apart for
 * the first, and how many events to make. It goes on to a step that says how many events will be made
 * before anything is made ({@see ReviewRepeat}).
 */
final readonly class ShowRepeatEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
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
            return $this->answers->refusedPage($event, 'readManagedEvent', 'Repeat the event');
        }

        return new Response($this->views->make('admin.events.repeat', ['managed' => $event, 'event' => $event->event])->render());
    }
}
