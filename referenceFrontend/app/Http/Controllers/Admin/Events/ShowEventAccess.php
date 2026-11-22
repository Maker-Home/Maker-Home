<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/access`: the form for what a registration for an event lets its holder into
 * (setEventAccess, docs/design.md EVT-34), a form's own page that the event's Access card opens in a modal:
 * the doors, the tools, each waiting for an instructor or not, the window before and after each meeting,
 * whether outside doors wait for an instructor, and each door kept unlocked by itself (EVT-39), a door not
 * set yet starting at the first meeting's window, drawn from what readEvent answers and offered
 * from the areas and tools the admin may see ({@see EventAccessChoices}). It carries its own idempotency
 * key, the one it last sent where that sending's outcome is not known.
 */
final readonly class ShowEventAccess
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventAccessChoices  $choices  The areas and tools to tick.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private EventAccessChoices $choices,
        private IdempotencyKeys $keys,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'Access');
        if ($unopened !== null) {
            return $unopened;
        }
        $managed = $this->api->readEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->answers->refusedPage($managed, 'readEvent', 'Access');
        }

        return new Response($this->views->make('admin.events.access', [
            'event' => $managed,
            'choices' => $this->choices->around($managed->access, self::firstMeetingSeconds($managed)),
            'idempotencyKey' => $this->keys->forForm($request, SetEventAccess::FORM),
        ])->render());
    }

    /**
     * The length of the event's first meeting, from which a door not kept unlocked yet starts.
     *
     * @param  CalendarEvent  $managed  The event as readEvent answered it.
     * @return ?int Null for an event with no meeting yet.
     */
    private static function firstMeetingSeconds(CalendarEvent $managed): ?int
    {
        $first = $managed->meetings[0] ?? null;

        return $first === null ? null : max(0, $first->endsAt->getTimestamp() - $first->startsAt->getTimestamp());
    }
}
