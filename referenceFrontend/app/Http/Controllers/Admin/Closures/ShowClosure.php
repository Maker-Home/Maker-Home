<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\ClosureState;
use App\ApiClient\EventState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Closures\ClosurePermission;
use App\Services\Admin\Closures\PeriodEvents;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures/{closureId}`: one closure (readClosure, docs/design.md EVT-27): its facts, who
 * declared it where the answer gives a name, a link to its announcement, and, once lifted, when, by whom
 * and a link to the reopening announcement, each link drawn disabled where the person may not read
 * announcements; the events of its period as they now stand, published or canceled, each a link to its
 * page; and, while it is not lifted, Lift the closure, which opens its form in a modal
 * ({@see ShowLiftClosure}), drawn disabled where the person may not lift it ({@see ClosurePermission}).
 */
final readonly class ShowClosure
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PeriodEvents  $periodEvents  The events of its period.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes the events' refusal fit to show.
     * @param  ClosurePermission  $permission  Whether the person may lift it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PeriodEvents $periodEvents,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private ClosurePermission $permission,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(string $closureId): Response
    {
        $closure = $this->api->readClosure($closureId);
        if ($closure instanceof Refusal) {
            return $this->answers->refusedPage($closure, 'readClosure', 'Closure');
        }
        $unlisted = $this->answers->unlessRoleRefusal(PermissionKey::EventsEventViewAll);
        $events = $unlisted ?? $this->periodEvents->between($closure->startsAt, $closure->endsAt, [EventState::Published, EventState::Canceled]);

        return new Response($this->views->make('admin.closures.show', [
            'closure' => $closure,
            'events' => is_array($events) ? $events : [],
            'eventsRefusal' => match (true) {
                $events instanceof ShownRefusal => $events,
                $events instanceof Refusal => $this->refusals->forPerson($events, 'listEvents'),
                default => null,
            },
            'liftable' => $closure->state !== ClosureState::Lifted,
            'liftRefused' => $this->permission->refused(),
            'mayReadAnnouncements' => $this->person->holds(PermissionKey::MessagesBroadcastView),
        ])->render());
    }
}
