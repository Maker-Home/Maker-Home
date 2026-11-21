<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\ClosureState;
use App\ApiClient\EventState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Closures\PeriodEvents;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures/{closureId}`: one closure (readClosure, docs/design.md EVT-27): its facts, who
 * declared it where the answer gives a name, and, once lifted, when, by whom and the reopening
 * announcement; the events of its period as they now stand, published or canceled, each a link to its
 * page; and, while it is not lifted, the form that lifts it, which carries an idempotency key and leads
 * to the reauthentication, drawn disabled where the person may not declare closures.
 */
final readonly class ShowClosure
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PeriodEvents  $periodEvents  The events of its period.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes the events' refusal fit to show.
     * @param  IdempotencyKeys  $keys  The lift form's key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PeriodEvents $periodEvents,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): Response
    {
        $closure = $this->api->readClosure($closureId);
        if ($closure instanceof Refusal) {
            return $this->answers->refusedPage($closure, 'readClosure', 'Closure');
        }
        $unlisted = $this->answers->unlessRoleRefusal(PermissionKey::EventsEventViewAll);
        $events = $unlisted ?? $this->periodEvents->between($closure->startsAt, $closure->endsAt, [EventState::Published, EventState::Canceled]);
        $liftable = $closure->state !== ClosureState::Lifted;

        return new Response($this->views->make('admin.closures.show', [
            'closure' => $closure,
            'events' => is_array($events) ? $events : [],
            'eventsRefusal' => match (true) {
                $events instanceof ShownRefusal => $events,
                $events instanceof Refusal => $this->refusals->forPerson($events, 'listEvents'),
                default => null,
            },
            'liftable' => $liftable,
            'mayLift' => $this->person->holds(PermissionKey::EventsClosureDeclare),
            'idempotencyKey' => $liftable && $this->person->holds(PermissionKey::EventsClosureDeclare) ? $this->keys->forForm($request, LiftClosure::FORM) : null,
        ])->render());
    }
}
