<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/repeats/new`: the form that repeats an event as one act (repeatEvent,
 * docs/design.md EVT-15; decision 10 of the events plan): how it repeats, as three plain choices (every so
 * many weeks, each month on the same weekday, each month on the last such weekday), the weeks apart for
 * the first, and how many events to make. It goes on to a step that says how many events will be made
 * before anything is made ({@see ReviewRepeat}). Drawn again after the repeats were answered as a double
 * booking, it offers Save anyway, which makes them straight away ({@see RepeatEvent}) with an idempotency
 * key of its own.
 */
final readonly class ShowRepeatEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key Save anyway sends.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Repeat the event');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', 'Repeat the event');
        }

        return new Response($this->views->make('admin.events.repeat', ['event' => $event, 'idempotencyKey' => $this->keys->forForm($request, RepeatEvent::FORM)])->render());
    }
}
