<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Events\RepeatStart;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/repeats/new`: the form that repeats an event as one act (repeatEvent,
 * docs/design.md EVT-15), as the usual calendars draw it: a list of the usual rules, and a custom one of
 * every so many days, weeks, months or years, the weekdays of a weekly one and the day of the month of a
 * monthly one; and when it ends. The first meeting's day where the organization is words the choices
 * ({@see RepeatStart}). Save makes the repeats at once ({@see RepeatEvent}) with the form's idempotency
 * key. Drawn again after the repeats were answered as a double booking, it offers Save anyway, which
 * makes them as they are.
 */
final readonly class ShowRepeatEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key Save and Save anyway send.
     * @param  OrganizationTime  $time  The organization's zone, where the first meeting's day is read.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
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

        $first = $event->meetings[0]->startsAt ?? null;

        return new Response($this->views->make('admin.events.repeat', [
            'event' => $event,
            'start' => $first === null ? null : RepeatStart::of($first, $this->time->zone()),
            'idempotencyKey' => $this->keys->forForm($request, RepeatEvent::FORM),
        ])->render());
    }
}
